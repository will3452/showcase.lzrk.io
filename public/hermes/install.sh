#!/usr/bin/env bash
set -euo pipefail
umask 077

fail() {
    printf 'Showcase setup: %s\n' "$*" >&2
    exit 1
}

api_base=
agent_id=
checkout=
worker_url=
worker_sha=
runtime_url=
runtime_sha=

while (($#)); do
    (($# >= 2)) || fail "Missing value for $1. Copy the setup command again from Showcase."
    case "$1" in
        --api-base) api_base=$2 ;;
        --agent-id) agent_id=$2 ;;
        --checkout) checkout=$2 ;;
        --worker-url) worker_url=$2 ;;
        --worker-sha256) worker_sha=$2 ;;
        --runtime-url) runtime_url=$2 ;;
        --runtime-sha256) runtime_sha=$2 ;;
        *) fail 'Unexpected option. Copy the setup command again from Showcase.' ;;
    esac
    shift 2
done

[[ $(uname -s) == Linux ]] || fail 'Run this command on the Ubuntu host that runs Hermes.'
((EUID != 0)) || fail 'Run this command as the Hermes user, without sudo.'
[[ ${HOME:-} == /* && -d $HOME ]] || fail 'The Hermes user needs an accessible home directory.'
[[ $agent_id =~ ^[1-9][0-9]{0,17}$ ]] || fail 'Missing or invalid Showcase agent ID.'
[[ $worker_sha =~ ^[a-f0-9]{64}$ && $runtime_sha =~ ^[a-f0-9]{64}$ ]] || fail 'Missing or invalid release checksums.'

asset_base=${api_base%/api/agent/v1}
[[ $api_base == "$asset_base"/api/agent/v1 && $asset_base =~ ^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%-]+)*$ ]] ||
    fail 'Expected the HTTPS Showcase agent API URL from the setup command.'

validate_asset() {
    local expected="$asset_base/hermes/$1"
    [[ $2 == "$expected" || $2 == "$expected?v=$3" ]] || fail "Unexpected download URL for $1. Copy a fresh setup command from Showcase."
}

validate_asset worker.py "$worker_url" "$worker_sha"
validate_asset runtime.py "$runtime_url" "$runtime_sha"

for executable in curl python3 hermes sha256sum flock systemctl; do
    command -v "$executable" >/dev/null 2>&1 || fail "Required command not found: $executable."
done

without_control_chars() {
    [[ $1 != *[[:cntrl:]]* ]] || fail 'A configured path contains an unsupported control character.'
}

without_control_chars "$checkout"
[[ $checkout == /* ]] || fail 'Run the setup command from the absolute project checkout.'
checkout=$(cd -P -- "$checkout" && pwd -P) || fail 'The project checkout is unavailable to this user.'
python_bin=$(type -P python3)
hermes_bin=$(type -P hermes)
[[ $python_bin == /* && $hermes_bin == /* ]] || fail 'Add absolute directories for python3 and hermes to PATH and retry.'

if [[ -n ${HERMES_HOME:-} ]]; then
    without_control_chars "$HERMES_HOME"
    hermes_home=$(cd -P -- "$HERMES_HOME" && pwd -P) || fail 'The configured HERMES_HOME is unavailable.'
    export HERMES_HOME="$hermes_home"
fi

systemctl --user show-environment >/dev/null 2>&1 ||
    fail 'The user systemd session is unavailable. Sign in as the Hermes user on the Ubuntu host and retry.'

secret_file="$HOME/.config/showcase/SHOWCASE_AGENT_TOKEN"
[[ -r $secret_file && -s $secret_file ]] || fail "The existing agent token is missing or unreadable at $secret_file."
unset SHOWCASE_AGENT_TOKEN

config_home=${XDG_CONFIG_HOME:-$HOME/.config}
data_home=${XDG_DATA_HOME:-$HOME/.local/share}
[[ $config_home == /* && $data_home == /* ]] || fail 'XDG_CONFIG_HOME and XDG_DATA_HOME must be absolute paths.'
unit_dir="$config_home/systemd/user"
install_dir="$data_home/showcase-worker"
unit_name=showcase-worker.service
unit_path="$unit_dir/$unit_name"
managed_marker='# Installed by Showcase Hermes setup'

for value in "$checkout" "$python_bin" "$hermes_bin" "$unit_dir" "$install_dir" "$PATH" "${HERMES_HOME:-}"; do
    without_control_chars "$value"
done

stage=$(mktemp -d)
release_tmp=
unit_tmp=
unit_replaced=0
previous_active=0
previous_enablement=

restore_unit() {
    local failed=0

    systemctl --user stop "$unit_name" >/dev/null 2>&1 || failed=1
    systemctl --user disable "$unit_name" >/dev/null 2>&1 || failed=1
    if [[ -f $stage/previous.service ]]; then
        cp -- "$stage/previous.service" "$unit_path" || failed=1
    else
        rm -f -- "$unit_path" || failed=1
    fi
    systemctl --user daemon-reload || failed=1
    case "$previous_enablement" in
        enabled) systemctl --user enable "$unit_name" >/dev/null 2>&1 || failed=1 ;;
        enabled-runtime) systemctl --user enable --runtime "$unit_name" >/dev/null 2>&1 || failed=1 ;;
    esac
    if ((previous_active)); then
        systemctl --user start "$unit_name" || failed=1
    fi

    if ((failed)); then
        printf 'Showcase setup: Could not fully restore the previous service. Check systemctl --user status %s.\n' "$unit_name" >&2
    fi
}

cleanup() {
    local result=$?
    trap - EXIT

    if ((result && unit_replaced)); then
        restore_unit
    fi
    [[ -z $unit_tmp ]] || rm -f -- "$unit_tmp"
    [[ -z $release_tmp ]] || rm -rf -- "$release_tmp"
    rm -rf -- "$stage"
    exit "$result"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

checksum_matches() {
    local actual
    actual=$(sha256sum -- "$1") && [[ ${actual%% *} == "$2" ]]
}

download() {
    local name=$1 url=$2 checksum=$3 response
    response=$(curl --disable --proto '=https' --tlsv1.2 --silent --show-error --fail \
        --connect-timeout 10 --max-time 45 --output "$stage/$name" --write-out '%{http_code}' -- "$url") ||
        fail "Download failed for $name. Try a fresh setup command from Showcase."
    [[ $response == 200 ]] || fail "Unexpected download response for $name (HTTP $response)."
    checksum_matches "$stage/$name" "$checksum" || fail "Checksum mismatch for $name. Use a fresh setup command from Showcase."
}

download worker.py "$worker_url" "$worker_sha"
download runtime.py "$runtime_url" "$runtime_sha"

worker_args=(--api-base "$api_base" --agent-id "$agent_id" --checkout "$checkout" --hermes "$hermes_bin")
"$python_bin" "$stage/worker.py" "${worker_args[@]}" --check ||
    fail 'Worker checks failed. Resolve the issue above and run the same setup command again.'

mkdir -p -- "$unit_dir" "$install_dir/releases"
[[ -O $install_dir && ! -L $install_dir && -O $install_dir/releases && ! -L $install_dir/releases ]] ||
    fail 'The worker installation directories must belong to this user.'
[[ ! -L $install_dir/install.lock ]] || fail 'The worker installation lock is not a regular file.'
exec 9>"$install_dir/install.lock"
flock -n 9 || fail 'Another Showcase setup is running for this user.'

if [[ -e $unit_path || -L $unit_path ]]; then
    [[ -f $unit_path && -O $unit_path && ! -L $unit_path ]] || fail "An unmanaged service already exists at $unit_path."
    IFS= read -r first_line < "$unit_path" || fail "Could not read the existing service at $unit_path."
    [[ $first_line == "$managed_marker" ]] || fail "An unmanaged service already exists at $unit_path."
fi

loaded_unit=$(systemctl --user show "$unit_name" --property=FragmentPath --value 2>/dev/null || :)
registered_unit=$(systemctl --user list-unit-files --no-legend "$unit_name" 2>/dev/null || :)
[[ -z $loaded_unit || $loaded_unit -ef $unit_path ]] || fail "The service name $unit_name is already in use by another unit."
[[ -z $registered_unit || -f $unit_path ]] || fail "The service name $unit_name is already in use by another unit."
[[ -z $(systemctl --user show "$unit_name" --property=DropInPaths --value 2>/dev/null || :) ]] ||
    fail "The service $unit_name has overrides that must be reviewed before installation."

release_hash=$(printf '%s\n%s\n' "$worker_sha" "$runtime_sha" | sha256sum)
release_dir="$install_dir/releases/${release_hash%% *}"
if [[ -e $release_dir || -L $release_dir ]]; then
    [[ -d $release_dir && -O $release_dir && ! -L $release_dir && ! -L $release_dir/worker.py && ! -L $release_dir/runtime.py ]] &&
        checksum_matches "$release_dir/worker.py" "$worker_sha" && checksum_matches "$release_dir/runtime.py" "$runtime_sha" ||
        fail 'The existing worker release does not match its checksums.'
else
    release_tmp=$(mktemp -d "$install_dir/releases/.new.XXXXXX")
    cp -- "$stage/worker.py" "$stage/runtime.py" "$release_tmp/"
    mv -T -- "$release_tmp" "$release_dir"
    release_tmp=
fi

unit_word() {
    local value=$1
    value=${value//\\/\\\\}
    value=${value//\"/\\\"}
    value=${value//%/%%}
    printf '"%s"' "$value"
}

unit_tmp=$(mktemp "$unit_dir/.showcase-worker.XXXXXX")
{
    printf '%s\n' "$managed_marker"
    cat <<'UNIT'
[Unit]
Description=Showcase ticket worker for Hermes
StartLimitIntervalSec=0

[Service]
Type=notify
NotifyAccess=main
TimeoutStartSec=45s
TimeoutStopSec=3s
KillMode=control-group
Restart=on-failure
RestartSec=2s
RestartPreventExitStatus=78
UMask=0077
UnsetEnvironment=SHOWCASE_AGENT_TOKEN
UNIT
    printf 'Environment=%s\n' "$(unit_word "PATH=$PATH")"
    if [[ -n ${HERMES_HOME:-} ]]; then
        printf 'Environment=%s\n' "$(unit_word "HERMES_HOME=$HERMES_HOME")"
    fi
    printf 'ExecStart=%s %s' "$(unit_word ":$python_bin")" "$(unit_word "$release_dir/worker.py")"
    for argument in "${worker_args[@]}"; do
        printf ' %s' "$(unit_word "$argument")"
    done
    printf '\n\n[Install]\nWantedBy=default.target\n'
} > "$unit_tmp"

if systemctl --user is-active --quiet "$unit_name"; then
    previous_active=1
fi
previous_enablement=$(systemctl --user is-enabled "$unit_name" 2>/dev/null || :)
if [[ -f $unit_path ]]; then
    cp -- "$unit_path" "$stage/previous.service"
fi

if cmp -s -- "$unit_tmp" "$unit_path"; then
    unit_changed=0
else
    mv -fT -- "$unit_tmp" "$unit_path"
    unit_changed=1
    unit_replaced=1
fi

if ((! previous_active)) || [[ $previous_enablement != enabled ]]; then
    # Roll back first starts and changes to the enabled state as well as file replacements.
    unit_replaced=1
fi
systemctl --user daemon-reload || fail 'The user systemd manager rejected the worker setup.'
if [[ $previous_enablement != enabled ]]; then
    systemctl --user enable "$unit_name" || fail 'Could not enable the Showcase worker.'
fi
if ((previous_active && unit_changed)); then
    systemctl --user restart "$unit_name" || fail 'The updated worker failed to start. Check its journal for the cause.'
elif ((! previous_active)); then
    systemctl --user start "$unit_name" || fail "The worker failed to start. Check journalctl --user -u $unit_name -n 30."
fi
printf 'Showcase worker (%s): ' "$unit_name"
systemctl --user is-active "$unit_name" || fail "The worker is not active. Check journalctl --user -u $unit_name -n 30."

if [[ $(loginctl show-user "$EUID" --property=Linger --value 2>/dev/null || :) == no ]]; then
    printf 'User lingering is disabled on this host. The user service may stop after logout.\n' >&2
fi
