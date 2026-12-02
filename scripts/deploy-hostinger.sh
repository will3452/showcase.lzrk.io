#!/bin/bash
set -euo pipefail
umask 077

readonly repository='https://github.com/will3452/showcase.lzrk.io'
readonly site_url='https://showcase.lzrk.io'
readonly main_ref='refs/heads/main'
site=$(cd -- "${1:-$(dirname -- "${BASH_SOURCE[0]}")}" && pwd -P) || exit 1
readonly site
readonly webroot="$site/public_html"
readonly releases="$site/releases"
readonly shared="$site/shared"

fail() {
    printf 'Showcase deploy: %s\n' "$*" >&2
    exit 1
}

[[ -d "$site" && -L "$webroot" && -d "$webroot" ]] || fail 'Expected an existing public_html release symlink.'
[[ -d "$releases" && -r "$shared/.env" && -d "$shared/storage" ]] || fail 'The releases or shared Laravel files are missing.'

exec 9>"$site/.deploy.lock"
flock -n -E 75 9 || {
    [[ $? == 75 ]] && exit 0
    fail 'Could not acquire the deployment lock.'
}

php_binary=${SHOWCASE_PHP_BIN:-php}
if [[ -z "${SHOWCASE_PHP_BIN:-}" && -x /opt/alt/php83/usr/bin/php ]]; then
    php_binary=/opt/alt/php83/usr/bin/php
fi

main_sha() {
    local tip sha
    tip=$(GIT_TERMINAL_PROMPT=0 GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 \
        git -C "$site" -c credential.helper= -c http.sslVerify=true \
        -c http.lowSpeedLimit=100 -c http.lowSpeedTime=15 \
        ls-remote --exit-code "$repository.git" "$main_ref") || return 1
    sha=${tip%%$'\t'*}
    [[ $sha =~ ^[0-9a-f]{40}$ && "$tip" == "$sha"$'\t'"$main_ref" ]] || return 1
    printf '%s\n' "$sha"
}

revision=$(main_sha) || fail 'Could not verify the main branch revision.'
if [[ -f "$webroot/revision.txt" && "$(<"$webroot/revision.txt")" == "$revision" ]]; then
    exit 0
fi

previous=$(readlink "$webroot")
stage=$(mktemp -d "$releases/.deploy.XXXXXXXX")
candidate=''
switch_started=0
committed=0

switch_webroot() {
    local link="$stage/next-webroot"
    rm -f -- "$link" && ln -s -- "$1" "$link" &&
        "$php_binary" -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' -- "$link" "$webroot" >/dev/null 2>&1
}

cleanup() {
    local status=$?
    trap - EXIT

    if (( switch_started && ! committed )); then
        if switch_webroot "$previous"; then
            printf 'Showcase deploy: Restored the previous web root.\n' >&2
            switch_started=0
        else
            printf 'Showcase deploy: Could not restore the previous web root.\n' >&2
            status=1
        fi
    fi

    if [[ -n "$candidate" ]] && (( ! committed && ! switch_started )); then
        rm -rf -- "$candidate"
    fi
    rm -rf -- "$stage"
    exit "$status"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

release_url="$repository/releases/download/deploy-$revision"
download=(curl --disable --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 8 --max-time 90)
checksum="$stage/showcase.tar.gz.sha256"
archive="$stage/showcase.tar.gz"

status=$("${download[@]}" --output "$checksum" --write-out '%{http_code}' "$release_url/showcase.tar.gz.sha256") || fail 'Could not download the release checksum.'
[[ "$status" != 404 ]] || exit 0
[[ "$status" == 200 ]] || fail "The release checksum returned HTTP $status."

read -r expected filename extra <"$checksum" || fail 'The release checksum is invalid.'
[[ $expected =~ ^[0-9a-f]{64}$ && "$filename" == 'showcase.tar.gz' && -z "$extra" ]] || fail 'The release checksum is invalid.'
"${download[@]}" --fail --output "$archive" "$release_url/showcase.tar.gz" || fail 'Could not download the release archive.'
actual=$(sha256sum "$archive") || fail 'Could not calculate the release checksum.'
[[ "${actual%% *}" == "$expected" ]] || fail 'The archive did not match the release checksum.'

LC_ALL=C tar -tzf "$archive" >"$stage/paths" 2>"$stage/tar-errors" || fail 'Could not list the release archive.'
[[ ! -s "$stage/tar-errors" ]] || fail 'Tar reported unexpected archive paths.'
LC_ALL=C tar -tvzf "$archive" >"$stage/members" 2>"$stage/tar-errors" || fail 'Could not read the release archive metadata.'
[[ ! -s "$stage/tar-errors" ]] || fail 'Tar reported unexpected archive members.'

LC_ALL=C awk '
    { path = $0; sub(/^\.\//, "", path) }
    path == "" || path == "." { next }
    path ~ /[^A-Za-z0-9._+@ \/-]/ || path ~ /^\// || path ~ /\/\// { exit 1 }
    path ~ /(^|\/)\.\.?(\/|$)/ || path ~ /(^|\/)\.(env|git)([.\/]|$)/ { exit 1 }
    path !~ /^(app|bootstrap|config|database|public|resources|routes|vendor)(\/|$)/ &&
        path !~ /^(artisan|composer\.json|composer\.lock|REVISION)$/ { exit 1 }
    path ~ /^bootstrap\/cache\// && path !~ /^bootstrap\/cache\/(\.gitignore)?$/ { exit 1 }
' "$stage/paths" || fail 'The archive contains an unexpected path.'

LC_ALL=C awk '
    substr($0, 1, 1) !~ /^[d-]$/ || substr($0, 2, 9) ~ /[^rwx-]/ { exit 1 }
    END { if (NR == 0) exit 1 }
' "$stage/members" || fail 'The archive contains links, special files, or unexpected permissions.'

build="$stage/app"
mkdir -m 0755 -- "$build"
(umask 022; tar --no-same-owner --no-same-permissions -xzf "$archive" -C "$build") || fail 'Could not extract the release archive.'
[[ -f "$build/REVISION" && "$(<"$build/REVISION")" == "$revision" ]] || fail 'The archive revision does not match main.'
[[ -f "$build/public/revision.txt" && "$(<"$build/public/revision.txt")" == "$revision" ]] || fail 'The public revision marker does not match main.'
[[ -f "$build/artisan" && -f "$build/vendor/autoload.php" && -f "$build/public/index.php" ]] || fail 'The archive is missing the Laravel application.'

ln -s -- "$shared/.env" "$build/.env"
ln -s -- "$shared/storage" "$build/storage"
latest=$(main_sha) || fail 'Could not confirm main before activation.'
[[ "$latest" == "$revision" ]] || exit 0

next_release="$releases/$revision-${stage##*.}"
[[ ! -e "$next_release" && ! -L "$next_release" ]] || fail 'A release directory with this name already exists.'
candidate="$next_release"
mv -- "$build" "$candidate"

artisan() {
    (cd -- "$candidate" && "$php_binary" artisan "$@") >/dev/null 2>&1
}

artisan migrate --force --no-interaction || fail 'Laravel migrations failed.'
artisan optimize --no-interaction || fail 'Laravel could not prepare the release cache.'

switch_started=1
switch_webroot "$candidate/public" || fail 'Could not activate the release web root.'

check_url=(curl --disable --silent --show-error --proto '=https' --connect-timeout 5 --max-time 12 --header 'Cache-Control: no-cache')
for attempt in 1 2 3; do
    nonce="$revision-${stage##*.}-$attempt"
    if health=$("${check_url[@]}" --output /dev/null --write-out '%{http_code}' "$site_url/up?deployment=$nonce") &&
        [[ "$health" == 200 ]] &&
        marker=$("${check_url[@]}" --output "$stage/live-revision" --write-out '%{http_code}' "$site_url/revision.txt?deployment=$nonce") &&
        [[ "$marker" == 200 && "$(<"$stage/live-revision")" == "$revision" ]] &&
        homepage=$("${check_url[@]}" --output /dev/null --write-out '%{http_code}' "$site_url/?deployment=$nonce") &&
        [[ "$homepage" == 200 ]]; then
        committed=1
        printf 'Showcase deploy: Published %s.\n' "$revision"
        exit 0
    fi
    [[ "$attempt" == 3 ]] || sleep 2
done

fail 'The live release did not pass its HTTPS health and revision checks.'
