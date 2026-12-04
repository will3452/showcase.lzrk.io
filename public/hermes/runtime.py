#!/usr/bin/env python3
"""Run one Showcase ticket in the installed Hermes Python runtime."""

import argparse
import json
import os
import re
import subprocess
import sys
from contextlib import suppress
from pathlib import Path
from urllib.parse import urlsplit


RUNTIME_MODULE = "showcase_worker_boundary"
RUNTIME_SUFFIX = f"runpy.run_module('{RUNTIME_MODULE}', run_name='__main__', alter_sys=True)"
RUNTIME_ERROR = "Hermes could not prepare its local runtime. Check its profile and model using hermes doctor."
ENVIRONMENT_KEYS_TO_CLEAR = (
    "SHOWCASE_AGENT_TOKEN",
    "HERMES_YOLO_MODE",
    "HERMES_INTERACTIVE",
    "HERMES_GATEWAY_SESSION",
    "HERMES_KANBAN_TASK",
    "INVOCATION_ID",
)
TOOLS = {
    "plan": ["read_file", "search_files"],
    "build": ["read_file", "search_files", "write_file", "patch", "terminal"],
}
LOCAL_MODEL_TRANSPORTS = {"chat_completions", "codex_responses", "anthropic_messages", "bedrock_converse"}
MODE_INSTRUCTIONS = {
    "plan": (
        "Investigate the checkout with your read-only tools. Return a Markdown implementation plan "
        "with scope, steps, and verification for the owner's review. Do not implement or write files. "
        "For a completed PLAN return plan_markdown."
    ),
    "build": (
        "Implement the supplied prompt in the configured checkout and run relevant checks in the foreground. "
        "Leave changes for the owner's review. Do not push, merge, deploy, or start background jobs. "
        "For a completed BUILD return summary and list only the checks you actually ran in checks."
    ),
}


class RuntimeUnavailable(Exception):
    """An actionable diagnostic that is safe to display outside Hermes."""


def isolated_environment():
    return {key: value for key, value in os.environ.items() if key not in ENVIRONMENT_KEYS_TO_CLEAR}


def launch_runtime(args):
    hermes = Path(args.hermes)
    if not hermes.is_absolute() or not hermes.is_file() or not os.access(hermes, os.X_OK):
        raise RuntimeUnavailable("Choose an executable absolute Hermes launcher path and rerun setup.")

    diagnostic = "This Hermes launcher does not expose a supported local runtime. Update Hermes and rerun setup."
    env = isolated_environment()
    try:
        result = subprocess.run(
            [str(hermes), "--print-runtime-command", "--module", RUNTIME_MODULE],
            env=env, stdin=subprocess.DEVNULL, capture_output=True, check=True, timeout=12,
        )
        command = json.loads(result.stdout)
    except (OSError, ValueError, subprocess.SubprocessError):
        raise RuntimeUnavailable(diagnostic) from None

    if (
        not isinstance(command, list)
        or len(command) != 4
        or not all(isinstance(arg, str) for arg in command)
        or not Path(command[0]).is_absolute()
        or command[1:3] != ["-I", "-c"]
        or not command[3].endswith(RUNTIME_SUFFIX)
    ):
        raise RuntimeUnavailable(diagnostic)

    # Keep the official launcher's managed interpreter, profile bootstrap and package paths.
    # Replace only its last module dispatch, preserving stdin and this process's ownership.
    bootstrap = command[3].removesuffix(RUNTIME_SUFFIX)
    command[3] = (
        "import sys; sys.stdout = sys.stderr; "
        + bootstrap
        + "runpy.run_path(sys.argv.pop(1), run_name='__main__')"
    )
    try:
        os.execve(command[0], [*command, str(Path(__file__).resolve()), "--inside", *sys.argv[1:]], env)
    except (OSError, ValueError):
        raise RuntimeUnavailable(diagnostic) from None


def prepare_agent(checkout, ticket_type, *, check=False):
    from hermes_cli.config import (
        apply_terminal_config_to_env,
        load_config_readonly,
        require_parseable_user_config,
        split_model_config_default,
    )
    from hermes_cli.env_loader import load_hermes_dotenv

    load_hermes_dotenv()
    for key in ENVIRONMENT_KEYS_TO_CLEAR:
        os.environ.pop(key, None)
    os.environ["HERMES_SINGLE_QUERY_SESSION"] = "1"
    require_parseable_user_config()
    config = load_config_readonly()
    apply_terminal_config_to_env()
    if os.environ.get("TERMINAL_ENV", "local").strip().lower() != "local":
        raise RuntimeUnavailable("The worker needs a Hermes profile with the local terminal backend.")
    os.environ["TERMINAL_CWD"] = str(checkout)

    approvals = config.get("approvals") or {}
    mode = approvals.get("mode")
    single_query_mode = str(approvals.get("single_query_mode", "deny")).strip().lower()
    if mode is False or str(mode).strip().lower() == "off" or single_query_mode in {"approve", "off", "allow", "yes"}:
        raise RuntimeUnavailable("Enable Hermes tool approvals and set approvals.single_query_mode to deny for this profile.")

    from agent.skill_utils import parse_config_string_list
    from hermes_cli.anon_challenge import background_caller
    from hermes_cli.auth import AuthError
    from hermes_cli.profiles_run_elsewhere import require_home_runs_here
    from hermes_cli.runtime_provider import resolve_runtime_with_fallback
    from hermes_constants import resolve_reasoning_config
    from run_agent import AIAgent
    from tools.schemas import get_tool_definitions
    from tools.terminal_tool import register_task_env_overrides
    from tools.toolsets import create_custom_toolset, session_disabled_toolsets

    model_config = config.get("model")
    if not isinstance(model_config, dict):
        model_config = {"default": model_config}
    model, provider = split_model_config_default(model_config.get("default") or model_config.get("model"))
    if not model:
        raise RuntimeUnavailable("Set a default model in the Hermes profile before starting the worker.")
    requested = provider or model_config.get("provider")
    if model_config.get("openai_runtime") == "codex_app_server":
        raise RuntimeUnavailable("Use a Hermes model provider that runs inside the local Hermes runtime.")

    toolset = f"showcase_worker_{ticket_type}"
    allowed = TOOLS[ticket_type]
    create_custom_toolset(toolset, "Tools allowed for a Showcase ticket", tools=allowed)
    disabled = parse_config_string_list((config.get("agent") or {}).get("disabled_toolsets"))
    toolset_error = "Hermes could not limit its tools to the required Showcase ticket tools."
    if check:
        # Verify the configured runtime and tool allowlist without creating a model client or touching OAuth.
        require_home_runs_here()
        definitions = get_tool_definitions(
            enabled_toolsets=[toolset], disabled_toolsets=session_disabled_toolsets(disabled, "oneshot", oneshot=True),
            quiet_mode=True,
        )
        if {tool["function"]["name"] for tool in definitions} != set(allowed):
            raise RuntimeUnavailable(toolset_error)
        return None

    try:
        with background_caller():
            runtime, fallback = resolve_runtime_with_fallback(config, requested=requested, target_model=model)
    except AuthError:
        raise RuntimeUnavailable("Hermes needs model credentials or sign-in. Verify the profile in Hermes, then requeue the ticket.") from None
    if runtime.get("command") or runtime.get("api_mode") not in LOCAL_MODEL_TRANSPORTS:
        raise RuntimeUnavailable("Use a Hermes model provider that runs inside the local Hermes runtime.")
    if fallback:
        model = fallback["model"]

    instructions = (
        f"Work on a Showcase {ticket_type.upper()} ticket. Your input is JSON with the owner's title and prompt. "
        f"{MODE_INSTRUCTIONS[ticket_type]} Stay inside the configured checkout and do not access or reveal secrets. "
        "If Hermes requires an approval or an owner decision, stop and report blocked with a reason. "
        "If you cannot finish due to an execution error, return failed with a reason. "
        "Return one JSON object with outcome completed, blocked, or failed. Optional checks and links "
        "are arrays of strings, and links must be HTTP or HTTPS URLs."
    )
    agent = AIAgent(
        cwd=str(checkout), model=model, requested_provider=requested,
        provider=runtime.get("provider"), api_mode=runtime.get("api_mode"),
        base_url=runtime.get("base_url"), api_key=runtime.get("api_key"),
        credential_pool=runtime.get("credential_pool"), request_overrides=runtime.get("request_overrides"),
        reasoning_config=resolve_reasoning_config(config, model),
        enabled_toolsets=[toolset], disabled_toolsets=disabled,
        quiet_mode=True, tool_progress_mode="off", platform="oneshot", ephemeral_system_prompt=instructions,
        skip_memory=True, skip_background_review=True,
    )
    try:
        if set(agent.valid_tool_names) != set(allowed):
            raise RuntimeUnavailable(toolset_error)
        register_task_env_overrides(agent.session_id, {"cwd": str(checkout)})
    except Exception:
        with suppress(Exception):
            agent.close()
        raise
    return agent


def read_ticket():
    ticket = json.load(sys.stdin)
    if not isinstance(ticket, dict) or ticket.get("type") not in TOOLS:
        raise RuntimeUnavailable("The queue supplied an invalid Showcase ticket type.")
    if not all(isinstance(ticket.get(key), str) for key in ("title", "prompt")):
        raise RuntimeUnavailable("The queue supplied an invalid Showcase ticket prompt.")
    return {key: ticket.get(key) for key in ("id", "type", "title", "prompt", "source_plan_id")}


def normalize_result(response, ticket_type):
    if not isinstance(response, str):
        raise ValueError("Missing model response")
    response = response.strip()
    fence = re.fullmatch(r"```(?:json)?\s*\n(.*)\n```", response, re.DOTALL | re.IGNORECASE)
    report = json.loads(fence[1] if fence else response)
    if not isinstance(report, dict) or report.get("outcome") not in ("completed", "blocked", "failed"):
        raise ValueError("Invalid outcome")

    outcome = report["outcome"]
    field = {"plan": "plan_markdown", "build": "summary"}[ticket_type] if outcome == "completed" else "reason"
    value = report.get(field)
    if not isinstance(value, str) or not value.strip() or len(value) > (50000 if field == "plan_markdown" else 10000):
        raise ValueError("Invalid result content")
    result = {"outcome": outcome, field: value}
    for key, count, size in (("checks", 30, 1000), ("links", 20, 2048)):
        if key not in report:
            continue
        entries = report[key]
        if not isinstance(entries, list) or len(entries) > count or not all(
            isinstance(entry, str) and entry.strip() and len(entry) <= size for entry in entries
        ):
            raise ValueError("Invalid result list")
        if key == "links" and any(
            (url := urlsplit(entry)).scheme not in ("http", "https") or not url.hostname for entry in entries
        ):
            raise ValueError("Invalid result URL")
        result[key] = entries

    if re.search(r"sq_[A-Za-z0-9]{64}", json.dumps(result)):
        raise ValueError("Model result contains a queue credential")
    return result


def run_ticket(agent, ticket):
    from hermes_cli.anon_challenge import background_caller

    try:
        with background_caller():
            conversation = agent.run_conversation(
                user_message=json.dumps(ticket, ensure_ascii=False), task_id=agent.session_id,
            )
    except Exception:
        return {"outcome": "failed", "reason": "Hermes could not finish the local conversation."}
    if not isinstance(conversation, dict) or conversation.get("completed") is not True:
        return {"outcome": "failed", "reason": "Hermes did not complete its local conversation."}
    try:
        return normalize_result(conversation.get("final_response"), ticket["type"])
    except (ValueError, TypeError):
        return {"outcome": "failed", "reason": "Hermes did not return a valid Showcase ticket result."}


def emit(payload):
    print(json.dumps(payload), file=sys.__stdout__, flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--hermes", required=True)
    parser.add_argument("--checkout", required=True, type=Path)
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--inside", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()

    try:
        if not args.checkout.is_absolute() or not args.checkout.is_dir():
            raise RuntimeUnavailable("Choose the absolute path of an existing local checkout and rerun setup.")
        if not args.inside:
            launch_runtime(args)

        checkout = args.checkout.resolve()
        os.chdir(checkout)
        ticket = None if args.check else read_ticket()
        if args.check:
            for ticket_type in TOOLS:
                prepare_agent(checkout, ticket_type, check=True)
            emit({"message": "Hermes local runtime is ready. Model access is checked when a ticket runs."})
        else:
            agent = prepare_agent(checkout, ticket["type"])
            try:
                emit(run_ticket(agent, ticket))
            finally:
                with suppress(Exception):
                    agent.close()
        return 0
    except RuntimeUnavailable as error:
        message = str(error)
    except Exception:
        message = RUNTIME_ERROR

    if args.check:
        emit({"message": message})
        return 1
    emit({"outcome": "blocked", "reason": message})
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
