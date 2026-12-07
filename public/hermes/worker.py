#!/usr/bin/env python3
"""Poll the Showcase queue and run one supervised Hermes attempt at a time."""

import argparse
from contextlib import suppress
import fcntl
from http.client import HTTPException
import ipaddress
import json
import os
from pathlib import Path
import re
import signal
import socket
import stat
import subprocess
import sys
import tempfile
import threading
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, HTTPSHandler, Request, build_opener


STOP = threading.Event()
TOKEN_PATH = Path.home() / ".config/showcase/SHOWCASE_AGENT_TOKEN"
MAX_BYTES = 1024 * 1024
REQUEST_TIMEOUT = 5
STOP_MARGIN = 7
RETRY_EXIT = 75
CONFIG_EXIT = 78


class ConfigurationError(Exception):
    pass


class RetryLater(Exception):
    def __init__(self, seconds=2):
        self.seconds = seconds


class ApiError(Exception):
    def __init__(self, status):
        self.status = status


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def now():
    if hasattr(time, "CLOCK_BOOTTIME"):
        return time.clock_gettime(time.CLOCK_BOOTTIME)
    return time.monotonic()


def connect_for_https(address, timeout, source_address=None):
    deadline = now() + timeout
    addresses = sorted(
        socket.getaddrinfo(*address, type=socket.SOCK_STREAM),
        key=lambda entry: entry[0] != socket.AF_INET,
    )
    last_error = OSError("No TCP addresses were available.")
    for index, (family, kind, protocol, _, destination) in enumerate(addresses):
        remaining = deadline - now()
        if remaining <= 0:
            break
        connection = None
        try:
            connection = socket.socket(family, kind, protocol)
            # Leave time for fallback when a network family or address is unreachable.
            connection.settimeout(remaining / (len(addresses) - index))
            if source_address is not None:
                connection.bind(source_address)
            connection.connect(destination)
            remaining = deadline - now()
            if remaining <= 0:
                raise TimeoutError("The TCP connection deadline elapsed.")
            connection.settimeout(remaining)
            return connection
        except OSError as error:
            if connection is not None:
                connection.close()
            last_error = error
    raise last_error


class QueueHTTPSHandler(HTTPSHandler):
    def do_open(self, http_class, req, **connection_options):
        def connection_for_request(*args, **kwargs):
            connection = http_class(*args, **kwargs)
            connection._create_connection = connect_for_https
            return connection

        # The standard handler still owns verified TLS, SNI, and proxy tunneling.
        return super().do_open(connection_for_request, req, **connection_options)


def api_base(value, allow_loopback_http):
    try:
        url = urlsplit(value)
        if (
            url.hostname
            and url.port != 0
            and url.username is None
            and url.password is None
            and url.path == "/api/agent/v1"
            and not url.query
            and not url.fragment
        ):
            if url.scheme == "https":
                return value
            if allow_loopback_http and url.scheme == "http" and ipaddress.ip_address(url.hostname).is_loopback:
                return value
    except ValueError:
        pass
    raise ConfigurationError("Use the Showcase HTTPS API base ending in /api/agent/v1.")


def read_token():
    try:
        fd = os.open(TOKEN_PATH, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, "rb") as file:
            info = os.fstat(file.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o600:
                raise ConfigurationError("The Showcase token file must be owned by this account with permissions 0600.")
            token = file.read(129).strip()
    except FileNotFoundError:
        raise ConfigurationError("Save your existing token in ~/.config/showcase/SHOWCASE_AGENT_TOKEN.") from None
    except OSError:
        raise ConfigurationError("Could not open the private Showcase token file.") from None
    if not re.fullmatch(rb"sq_[A-Za-z0-9]{64}", token):
        raise ConfigurationError("The Showcase token file does not contain a valid agent token.")
    return token.decode("ascii")


class Api:
    def __init__(self, base, token):
        self.base = base
        self.opener = build_opener(NoRedirect(), QueueHTTPSHandler())
        self.headers = {"Authorization": "Bearer " + token, "Accept": "application/json"}
        self.inflight = None

    def request(self, method, path="", result=None, timeout=REQUEST_TIMEOUT):
        if STOP.is_set():
            raise InterruptedError
        if timeout <= 0 or (self.inflight and self.inflight.is_alive()):
            raise RetryLater()
        started = now()
        end = started + min(timeout, REQUEST_TIMEOUT)
        received = []

        def send():
            headers = self.headers.copy()
            body = None
            try:
                if result is not None:
                    headers["Content-Type"] = "application/json"
                    body = json.dumps(result, ensure_ascii=False).encode()
                request = Request(self.base + path, headers=headers, data=body, method=method)
                with self.opener.open(request, timeout=min(timeout, REQUEST_TIMEOUT)) as response:
                    if response.status == 204:
                        received.append(None)
                        return
                    if response.status != 200:
                        received.append(ApiError(response.status))
                        return
                    raw = response.read(MAX_BYTES + 1)
                    if len(raw) > MAX_BYTES:
                        received.append(ConfigurationError("The Showcase API response exceeded the worker limit."))
                        return
                    received.append(json.loads(raw))
            except HTTPError as error:
                with error:
                    if error.code in {408, 429} or 500 <= error.code <= 599:
                        seconds = error.headers.get("Retry-After", "")
                        received.append(RetryLater(max(2, min(int(seconds), 300)) if re.fullmatch(r"\d{1,6}", seconds) else 2))
                    else:
                        received.append(ApiError(error.code))
            except (URLError, OSError, HTTPException):
                received.append(RetryLater())
            except (UnicodeDecodeError, ValueError):
                received.append(ConfigurationError("The Showcase API did not return a valid JSON response."))

        self.inflight = threading.Thread(target=send, daemon=True)
        self.inflight.start()
        while self.inflight.is_alive():
            if STOP.is_set():
                raise InterruptedError
            remaining = end - now()
            if remaining <= 0:
                raise RetryLater()
            self.inflight.join(min(remaining, 0.2))
        if STOP.is_set():
            raise InterruptedError
        if now() >= end or not received:
            raise RetryLater()
        if isinstance(received[0], Exception):
            raise received[0]
        return received[0], started


def require_id(value):
    if type(value) is not int or not 0 < value < 10**18:
        raise ConfigurationError("The Showcase API returned an invalid ticket or claim identifier.")
    return value


def lease(response, started, attempt_id):
    if not isinstance(response, dict) or not isinstance(response.get("claim"), dict):
        raise ConfigurationError("The Showcase API returned an invalid claim.")
    if require_id(response["claim"].get("id")) != attempt_id:
        raise ConfigurationError("The Showcase API returned an unexpected claim identifier.")
    seconds = response.get("expires_in_seconds")
    if type(seconds) is not int or seconds < 0:
        raise ConfigurationError("The Showcase API returned an invalid claim deadline.")
    # Count time spent waiting for the HTTP response against the available lease.
    return started + seconds


def identity(api, agent_id):
    response, _ = api.request("GET")
    agent = response.get("agent") if isinstance(response, dict) else None
    if not isinstance(agent, dict) or type(agent.get("id")) is not int or agent["id"] != agent_id:
        raise ConfigurationError("The token belongs to a different Showcase agent.")
    allowed = agent.get("allowed_types")
    if not isinstance(allowed, list) or not allowed or any(value not in ("plan", "build") for value in allowed):
        raise ConfigurationError("Allow PLAN or BUILD for this agent in Showcase.")
    timing = [response.get(field) for field in ("lease_seconds", "renew_after_seconds", "poll_after_seconds")]
    if any(type(value) is not int or value < 1 for value in timing) or timing[0] <= STOP_MARGIN + 1:
        raise ConfigurationError("The Showcase queue returned unsafe lease or polling settings.")
    _, renew_after, poll_after = timing
    scopes = ", ".join(kind.upper() for kind in ("plan", "build") if kind in allowed)
    return renew_after, poll_after, f"Connected to Showcase agent {agent_id} ({scopes})."


def stop_group(process):
    try:
        os.killpg(process.pid, signal.SIGTERM)
    except ProcessLookupError:
        process.wait()
        return
    try:
        process.wait(timeout=0.5)
    except subprocess.TimeoutExpired:
        pass
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait(timeout=0.5)


class Runtime:
    def __init__(self, hermes, checkout):
        self.command = [
            sys.executable, str(Path(__file__).resolve().with_name("runtime.py")),
            "--hermes", hermes, "--checkout", checkout,
        ]
        self.checkout = checkout
        self.env = os.environ.copy()
        self.env.pop("SHOWCASE_AGENT_TOKEN", None)
        self.env.pop("NOTIFY_SOCKET", None)

    def start(self, output, stdin, *options):
        return subprocess.Popen(
            [*self.command, *options],
            cwd=self.checkout, env=self.env, stdin=stdin, stdout=output,
            stderr=subprocess.DEVNULL, start_new_session=True,
        )

    def check(self):
        with tempfile.TemporaryFile() as output:
            process = self.start(output, subprocess.DEVNULL, "--check")
            try:
                code = process.wait(timeout=20)
            except subprocess.TimeoutExpired:
                raise ConfigurationError("Hermes did not complete its runtime verification.") from None
            finally:
                stop_group(process)
            if code != 0:
                try:
                    message = self.read_output(output).get("message", "")
                except ValueError:
                    message = ""
                if not isinstance(message, str) or not message or len(message) > 240 or not message.isprintable() or "sq_" in message:
                    message = "Check the installed Hermes runtime and its local project access."
                raise ConfigurationError(message)

    def run(self, ticket, api, attempt_id, deadline, renew_after):
        if now() >= deadline - STOP_MARGIN:
            raise RetryLater()
        with tempfile.TemporaryFile() as output, tempfile.TemporaryFile() as stdin:
            stdin.write(json.dumps(ticket).encode())
            stdin.seek(0)
            process = self.start(output, stdin)
            try:
                next_renew = now()
                while process.poll() is None:
                    if STOP.is_set():
                        raise InterruptedError
                    current = now()
                    cutoff = deadline - STOP_MARGIN
                    if current >= cutoff:
                        raise RetryLater()
                    if current >= next_renew:
                        try:
                            response, started = api.request(
                                "POST", f"/claims/{attempt_id}/renew",
                                timeout=cutoff - current,
                            )
                            deadline = lease(response, started, attempt_id)
                            next_renew = min(started + renew_after, deadline - STOP_MARGIN - 1)
                            if next_renew <= now():
                                next_renew = now() + 0.25
                        except RetryLater as error:
                            next_renew = now() + error.seconds
                        continue
                    STOP.wait(min(0.25, next_renew - current, cutoff - current))
                if now() >= deadline - STOP_MARGIN:
                    raise RetryLater()
                if process.returncode != 0:
                    return {"outcome": "blocked", "reason": "Hermes did not finish this attempt. Check the local Hermes setup before requeueing."}, deadline
                try:
                    return validate_result(ticket["type"], self.read_output(output)), deadline
                except ValueError:
                    return {"outcome": "blocked", "reason": "Hermes did not return a valid Showcase result. Check its response before requeueing."}, deadline
            finally:
                stop_group(process)

    @staticmethod
    def read_output(output):
        output.seek(0)
        raw = output.read(MAX_BYTES + 1)
        if len(raw) > MAX_BYTES:
            raise ValueError
        result = json.loads(raw)
        if not isinstance(result, dict):
            raise ValueError
        return result


def validate_result(kind, result):
    outcome = result.get("outcome")
    if outcome not in ("completed", "failed", "blocked"):
        raise ValueError
    result = {key: value for key, value in result.items() if key in ("outcome", "plan_markdown", "summary", "reason", "checks", "links")}
    field = "reason" if outcome != "completed" else ("plan_markdown" if kind == "plan" else "summary")
    if field not in result or not isinstance(result[field], str) or not result[field].strip():
        raise ValueError
    for key, limit in (("plan_markdown", 50_000), ("summary", 10_000), ("reason", 10_000)):
        if key in result and (not isinstance(result[key], str) or len(result[key]) > limit):
            raise ValueError
    for key, limit, length in (("checks", 30, 1000), ("links", 20, 2048)):
        if key not in result:
            continue
        entries = result[key]
        if not isinstance(entries, list) or len(entries) > limit:
            raise ValueError
        for entry in entries:
            if not isinstance(entry, str) or not entry.strip() or len(entry) > length:
                raise ValueError
            if key == "links":
                link = urlsplit(entry)
                if link.scheme not in ("http", "https") or not link.hostname or link.username is not None:
                    raise ValueError
    json.dumps(result, ensure_ascii=False).encode()
    return result


class Journal:
    def __init__(self, directory, base, agent_id):
        self.directory = directory
        self.identity = {"api_base": base, "agent_id": agent_id}
        directory.mkdir(mode=0o700, parents=True, exist_ok=True)
        info = directory.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid() or info.st_mode & 0o077:
            raise ConfigurationError("The worker state directory must be private to this account.")
        self.path = directory / "attempt.json"

    def lock(self):
        file = os.fdopen(os.open(self.directory / "worker.lock", os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600), "w")
        try:
            fcntl.flock(file, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            file.close()
            raise ConfigurationError("A Showcase worker is already using this state directory.") from None
        return file

    def read(self):
        try:
            with self.path.open("rb") as file:
                data = json.loads(file.read(MAX_BYTES + 1000))
            if not isinstance(data, dict):
                raise ValueError
            if any(data.get(key) != value for key, value in self.identity.items()):
                raise ConfigurationError("The existing worker state belongs to a different Showcase connection.")
            require_id(data.get("id"))
            require_id(data.get("ticket_id"))
            if data.get("phase") not in ("running", "ready", "submitting"):
                raise ValueError
            if data["phase"] != "running" and not isinstance(data.get("result"), dict):
                raise ValueError
            return data
        except FileNotFoundError:
            return None
        except (OSError, ValueError):
            raise ConfigurationError("The worker could not recover its stored claim safely.") from None

    def write(self, state):
        with tempfile.NamedTemporaryFile(dir=self.directory, delete=False) as file:
            temporary = Path(file.name)
            try:
                file.write(json.dumps({**self.identity, **state}, ensure_ascii=False).encode())
                file.flush()
                os.fsync(file.fileno())
                os.replace(file.name, self.path)
                self.sync_directory()
            finally:
                temporary.unlink(missing_ok=True)

    def clear(self):
        self.path.unlink(missing_ok=True)
        self.sync_directory()

    def sync_directory(self):
        fd = os.open(self.directory, os.O_RDONLY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)


def publish(api, journal, state):
    attempt = state["id"]
    try:
        if state["phase"] == "ready":
            response, started = api.request("POST", f"/claims/{attempt}/renew")
            if now() >= lease(response, started, attempt):
                journal.clear()
                return
            state = {**state, "phase": "submitting"}
            journal.write(state)
        response, _ = api.request("POST", f"/claims/{attempt}/result", state["result"])
    except ApiError as error:
        if error.status in (404, 409):
            journal.clear()
            print(f"Claim {attempt} no longer accepts results.", flush=True)
            return
        if error.status == 422:
            # The server rejected the result without committing it. Leave the ticket for owner review.
            fallback = {"outcome": "blocked", "reason": "Showcase rejected the Hermes result. Check it before requeueing."}
            if state["result"] != fallback:
                journal.write({**state, "result": fallback})
                return
        raise
    if (
        not isinstance(response, dict)
        or response.get("claim_id") != attempt
        or response.get("ticket_id") != state["ticket_id"]
        or response.get("outcome") != state["result"]["outcome"]
    ):
        raise ConfigurationError("Showcase did not acknowledge the expected claim result.")
    journal.clear()
    print(f"Reported ticket {state['ticket_id']} ({state['result']['outcome']}).", flush=True)


def notify():
    address = os.environ.get("NOTIFY_SOCKET")
    if address:
        if address.startswith("@"):
            address = "\0" + address[1:]
        with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as channel:
            channel.sendto(b"READY=1", address)


def work(api, runtime, journal, agent_id, supervised):
    with journal.lock():
        previous = journal.read()
        renew_after, poll_after, connected = identity(api, agent_id)
        # A restart following a completed attempt prioritizes its durable result.
        checked = previous is None or previous["phase"] == "running"
        if checked:
            runtime.check()
        notify()
        print(connected, flush=True)
        while not STOP.is_set():
            try:
                if previous and previous["phase"] != "running":
                    publish(api, journal, previous)
                    previous = journal.read()
                    continue
                if not checked:
                    runtime.check()
                    checked = True
                response, started = api.request("POST", "/claims")
                if response is None:
                    STOP.wait(poll_after)
                    continue
                if not isinstance(response, dict) or not isinstance(response.get("claim"), dict):
                    raise ConfigurationError("The Showcase API returned an invalid claim.")
                attempt = require_id(response["claim"].get("id"))
                ticket = response.get("ticket")
                if (
                    not isinstance(ticket, dict)
                    or ticket.get("type") not in ("plan", "build")
                    or not isinstance(ticket.get("title"), str)
                    or not isinstance(ticket.get("prompt"), str)
                ):
                    raise ConfigurationError("The Showcase API returned an invalid ticket.")
                ticket = {key: ticket.get(key) for key in ("id", "type", "title", "prompt", "source_plan_id")}
                ticket_id = require_id(ticket.get("id"))
                deadline = lease(response, started, attempt)
                if (previous and previous["id"] >= attempt) or now() >= deadline - STOP_MARGIN:
                    STOP.wait(poll_after)
                    continue
                previous = {"id": attempt, "ticket_id": ticket_id, "phase": "running"}
                journal.write(previous)
                print(f"Claimed ticket {ticket_id} ({ticket['type'].upper()}).", flush=True)
                try:
                    result, deadline = runtime.run(ticket, api, attempt, deadline, renew_after)
                except RetryLater:
                    print(f"Stopped claim {attempt} before its unconfirmed lease expired.", flush=True)
                    return RETRY_EXIT
                except ApiError as error:
                    if error.status in (404, 409):
                        print(f"Stopped claim {attempt} because it is no longer active.", flush=True)
                        return RETRY_EXIT
                    raise
                previous = {**previous, "phase": "ready", "result": result}
                journal.write(previous)
                # Restarting the unit lets systemd clear descendants outside the process group
                # before this result releases the claim or the worker accepts another ticket.
                if supervised:
                    available = deadline - now() - STOP_MARGIN
                    if 0 < available < 15:
                        # Where possible, give the replacement process time to deliver this result.
                        with suppress(RetryLater, ApiError):
                            api.request("POST", f"/claims/{attempt}/renew", timeout=min(2, available))
                    return RETRY_EXIT
            except RetryLater as error:
                STOP.wait(error.seconds)
        return 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--api-base", required=True)
    parser.add_argument("--agent-id", required=True, type=int)
    parser.add_argument("--hermes", required=True)
    parser.add_argument("--checkout", required=True)
    parser.add_argument("--state-dir", type=Path, default=Path.home() / ".local/state/showcase")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--allow-loopback-http", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()
    os.umask(0o077)
    for signum in (signal.SIGINT, signal.SIGTERM):
        signal.signal(signum, lambda *_: STOP.set())
    try:
        require_id(args.agent_id)
        base = api_base(args.api_base, args.allow_loopback_http)
        if not Path(args.checkout).is_absolute() or not Path(args.checkout).is_dir():
            raise ConfigurationError("Run setup from the project directory Hermes should work in.")
        if not Path(args.hermes).is_absolute() or not Path(args.hermes).is_file() or not os.access(args.hermes, os.X_OK):
            raise ConfigurationError("The installed Hermes executable could not be found.")
        supervised = bool(os.environ.get("NOTIFY_SOCKET"))
        if not args.check and not supervised and not base.startswith("http://"):
            raise ConfigurationError("Start the Showcase worker using the installed Ubuntu systemd service.")
        api = Api(base, read_token())
        runtime = Runtime(args.hermes, args.checkout)
        if args.check:
            _, _, connected = identity(api, args.agent_id)
            runtime.check()
            print(connected, flush=True)
            return 0
        journal = Journal(args.state_dir, base, args.agent_id)
        return work(api, runtime, journal, args.agent_id, supervised)
    except InterruptedError:
        return 0
    except RetryLater:
        print("Could not reach the Showcase queue. Check the network or try again.", file=sys.stderr)
        return RETRY_EXIT
    except ApiError as error:
        if error.status == 401:
            message = "The Showcase token was rejected. Check the saved token for this agent."
        elif error.status == 403:
            message = "Showcase denied access. Check the agent's ticket permissions."
        else:
            message = f"The Showcase API rejected a worker request (HTTP {error.status})."
        print(message, file=sys.stderr)
        return CONFIG_EXIT
    except ConfigurationError as error:
        print(str(error), file=sys.stderr)
        return CONFIG_EXIT
    except (OSError, subprocess.TimeoutExpired):
        print("The Showcase worker could not access a required file or stop its local process.", file=sys.stderr)
        return RETRY_EXIT


if __name__ == "__main__":
    sys.exit(main())
