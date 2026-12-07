import io
import json
import os
import runpy
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest.mock import Mock, patch


WORKER = Path(__file__).resolve().parents[2] / 'public/hermes/worker.py'
TOKEN = 'sq_' + 't' * 64
API_PATH = '/api/agent/v1'
PLAN = '# Plan\n\nCheck the mobile layout.\n'
RUNTIME = '''
import json
import os
import sys
import time
from pathlib import Path

if '--check' in sys.argv:
    sys.exit(0)

ticket = json.load(sys.stdin)
project = Path(sys.argv[sys.argv.index('--checkout') + 1])
with (project / 'starts').open('a') as starts:
    starts.write(str(os.getpid()) + '\\n')
time.sleep(12 if (project / 'reject-renewal').exists() else 2.5)
if ticket['type'] == 'plan':
    print(json.dumps({'outcome': 'completed', 'plan_markdown': '# Plan\\n\\nCheck the mobile layout.\\n'}))
else:
    print(json.dumps({'outcome': 'completed', 'summary': 'Fixed it.', 'checks': ['Browser check passed.']}))
'''


class QueueServer(ThreadingHTTPServer):
    def __init__(self):
        super().__init__(('127.0.0.1', 0), QueueHandler)
        self.kind = 'plan'
        self.expire = False
        self.claims = 0
        self.renewals = 0
        self.results = []
        self.started_file = None

    def lease(self):
        now = datetime.now(timezone.utc)
        return {
            'claim': {'id': 9, 'expires_at': (now + timedelta(seconds=30)).isoformat()},
            'server_time': now.isoformat(),
            'expires_in_seconds': 30,
        }


class QueueHandler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def reply(self, code, data=None):
        self.send_response(code)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        if data is not None:
            self.wfile.write(json.dumps(data).encode())

    def do_GET(self):
        if self.path != API_PATH or self.headers.get('Authorization') != 'Bearer ' + TOKEN:
            return self.reply(401)
        self.reply(200, {
            'agent': {'id': 7, 'name': 'Hermes', 'allowed_types': ['plan', 'build']},
            'lease_seconds': 30,
            'renew_after_seconds': 1,
            'poll_after_seconds': 1,
        })

    def do_POST(self):
        length = int(self.headers.get('Content-Length', 0))
        body = self.rfile.read(length) if length else b''
        if self.headers.get('Authorization') != 'Bearer ' + TOKEN:
            return self.reply(401)
        if self.path == API_PATH + '/claims':
            self.server.claims += 1
            if self.server.results:
                return self.reply(204)
            return self.reply(200, {
                **self.server.lease(),
                'ticket': {'id': 5, 'type': self.server.kind, 'title': 'Mobile layout',
                           'prompt': 'Check the mobile layout.', 'source_plan_id': None},
            })
        if self.path == API_PATH + '/claims/9/renew':
            self.server.renewals += 1
            if self.server.expire:
                deadline = time.monotonic() + 3
                while not self.server.started_file.exists() and time.monotonic() < deadline:
                    time.sleep(0.025)
                return self.reply(409)
            return self.reply(200, self.server.lease())
        if self.path == API_PATH + '/claims/9/result':
            result = json.loads(body)
            self.server.results.append(result)
            return self.reply(200, {
                'claim_id': 9, 'ticket_id': 5, 'ticket_status': 'for_review', 'outcome': result['outcome'],
            })
        self.reply(404)


class WorkerIntegrationTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.home = Path(temporary.name)
        self.project = self.home / 'project'
        self.project.mkdir()
        secret = self.home / '.config/showcase/SHOWCASE_AGENT_TOKEN'
        secret.parent.mkdir(parents=True)
        secret.write_text(TOKEN + '\n')
        secret.chmod(0o600)
        self.worker = self.home / 'worker.py'
        shutil.copyfile(WORKER, self.worker)
        (self.home / 'runtime.py').write_text(RUNTIME)

        self.server = QueueServer()
        self.server.started_file = self.project / 'starts'
        thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        thread.start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)

        self.env = {**os.environ, 'HOME': str(self.home), 'PYTHONDONTWRITEBYTECODE': '1'}
        self.env.pop('NOTIFY_SOCKET', None)
        self.command = [
            sys.executable, str(self.worker), '--allow-loopback-http',
            '--api-base', f'http://127.0.0.1:{self.server.server_port}{API_PATH}',
            '--agent-id', '7', '--checkout', str(self.project), '--hermes', sys.executable,
        ]

    def spawn_worker(self):
        process = subprocess.Popen(self.command, env=self.env, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        self.addCleanup(self.stop_worker, process)
        return process

    def stop_worker(self, process):
        if process.poll() is None:
            process.terminate()
        try:
            process.communicate(timeout=4)
        except subprocess.TimeoutExpired:
            process.kill()
            process.communicate(timeout=4)

    def wait_until(self, predicate, timeout=8):
        deadline = time.monotonic() + timeout
        while not predicate() and time.monotonic() < deadline:
            time.sleep(0.03)
        self.assertTrue(predicate())

    def test_installation_check_authenticates_without_claiming_tickets(self):
        result = subprocess.run(self.command + ['--check'], env=self.env, text=True, capture_output=True, timeout=8)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.server.claims, 0)
        self.assertNotIn(TOKEN, result.stdout + result.stderr)

    def test_completed_plan_restarts_before_reporting_and_preserves_markdown(self):
        address = self.home / 'notify'
        notifications = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
        self.addCleanup(notifications.close)
        notifications.bind(str(address))
        notifications.settimeout(5)
        self.env['NOTIFY_SOCKET'] = str(address)

        first = self.spawn_worker()
        self.assertEqual(notifications.recv(64), b'READY=1')
        self.assertEqual(first.wait(timeout=8), 75, first.stdout.read())
        self.assertEqual(self.server.results, [])
        self.assertGreaterEqual(self.server.renewals, 1)

        self.spawn_worker()
        self.assertEqual(notifications.recv(64), b'READY=1')
        self.wait_until(lambda: bool(self.server.results))
        self.assertEqual(self.server.results, [{'outcome': 'completed', 'plan_markdown': PLAN}])
        self.assertEqual(len((self.project / 'starts').read_text().splitlines()), 1)

    def test_lost_build_claim_stops_the_run_without_submitting_a_result(self):
        self.server.kind = 'build'
        self.server.expire = True
        (self.project / 'reject-renewal').touch()
        worker = self.spawn_worker()
        self.wait_until(lambda: self.server.renewals > 0)
        self.assertEqual(worker.wait(timeout=5), 75)
        self.assertEqual(self.server.results, [])
        adapter_pid = int((self.project / 'starts').read_text().strip())
        with self.assertRaises(ProcessLookupError):
            os.kill(adapter_pid, 0)


class WorkerConnectionTest(unittest.TestCase):
    ipv4_address = ('192.0.2.10', 443)
    ipv6_address = ('2001:db8::10', 443, 0, 0)
    ipv4_dns = (socket.AF_INET, socket.SOCK_STREAM, socket.IPPROTO_TCP, '', ipv4_address)
    ipv6_dns = (socket.AF_INET6, socket.SOCK_STREAM, socket.IPPROTO_TCP, '', ipv6_address)

    def setUp(self):
        self.connect = runpy.run_path(str(WORKER))['connect_for_https']

    def test_ipv6_first_dns_does_not_delay_a_reachable_ipv4_address(self):
        second_ipv6 = (*self.ipv6_dns[:4], ('2001:db8::11', 443, 0, 0))
        addresses = [self.ipv6_dns, second_ipv6, self.ipv4_dns]
        with patch.object(socket, 'getaddrinfo', return_value=addresses), patch.object(socket, 'socket') as create_socket:
            self.assertIs(self.connect(('showcase.test', 443), 5), create_socket.return_value)

        create_socket.assert_called_once_with(socket.AF_INET, socket.SOCK_STREAM, socket.IPPROTO_TCP)
        create_socket.return_value.connect.assert_called_once_with(self.ipv4_address)

    def test_ipv6_fallback_preserves_the_remaining_connection_budget(self):
        ipv4_socket, ipv6_socket = Mock(), Mock()
        ipv4_socket.connect.side_effect = TimeoutError()
        addresses = [self.ipv4_dns, self.ipv6_dns]
        with patch.object(socket, 'getaddrinfo', return_value=addresses):
            with patch.object(socket, 'socket', side_effect=[ipv4_socket, ipv6_socket]):
                with patch.dict(self.connect.__globals__, {'now': Mock(side_effect=[0, 0, 2.5, 2.6])}):
                    self.assertIs(self.connect(('showcase.test', 443), 5), ipv6_socket)

        ipv4_socket.settimeout.assert_called_once_with(2.5)
        ipv4_socket.close.assert_called_once_with()
        ipv6_socket.connect.assert_called_once_with(self.ipv6_address)
        self.assertEqual([call.args[0] for call in ipv6_socket.settimeout.call_args_list], [2.5, 2.4])


class HermesRuntimeContractTest(unittest.TestCase):
    def test_ticket_types_and_markdown_are_preserved_by_the_runtime_adapter(self):
        runtime = runpy.run_path(str(WORKER.with_name('runtime.py')))
        prompt = '# Instructions\n\n    Preserve indentation.\n'
        for kind, field in [('plan', 'plan_markdown'), ('build', 'summary')]:
            with self.subTest(kind=kind):
                ticket = {'id': 3, 'type': kind, 'title': 'Mobile layout', 'prompt': prompt}
                with patch('sys.stdin', io.StringIO(json.dumps(ticket))):
                    self.assertEqual(runtime['read_ticket']()['prompt'], prompt)
                response = {'outcome': 'completed', field: prompt}
                self.assertEqual(runtime['normalize_result'](json.dumps(response), kind), response)


if __name__ == '__main__':
    unittest.main()
