#!/usr/bin/env bash
# Checks a built program the way a new user meets it: on a system without PHP, and with the oldest glibc it supports.
#
#   packaging/smoke-test.sh <program> <version>
set -euo pipefail

program=$(realpath "${1:?Give the program}")
version=${2:?Give the version it must have}

docker run --rm --init --user 1000:1000 -e HOME=/tmp/home -e VERSION="${version#v}" -e APP_ENV=dev \
    -v "$program:/usr/local/bin/ticket-runner:ro" -i almalinux:8 bash -euo pipefail <<'CONTAINER'
fail() { echo "FAILED: $*" >&2; exit 1; }
mkdir "$HOME"
cd "$HOME"

said=$(ticket-runner --version)
[ "$said" = "Ticket Runner $VERSION" ] || fail "--version said \"$said\""

ls -d "$HOME"/.cache/ticket-runner/frankenphp_* > /dev/null || fail 'the app is not unpacked in the cache folder'
! ls -d /tmp/frankenphp_* 2> /dev/null || fail 'the app is unpacked in the temporary folder'

# APP_ENV above is that of another project, and must not matter.
ticket-runner about | grep -q 'Environment *prod' || fail 'a command does not work'
ticket-runner no-such-command > /dev/null 2>&1 && fail 'a failed command must end with an error'

ticket-runner > serve.log 2>&1 &
server=$!
page=
for _ in $(seq 100); do
    page=$(curl -fs http://127.0.0.1:47800/ || true)
    [ -z "$page" ] || break
    sleep 0.2
done
grep -q 'No projects yet.' <<< "$page" || { cat serve.log; fail 'the page does not load'; }
curl -fs http://127.0.0.1:47800/app.css | grep -q '{' || fail 'the styles do not load'
curl -fs -o /dev/null http://127.0.0.2:47800/ && fail 'other addresses can open the pages'
[ -f "$HOME/.local/share/ticket-runner/ticket-runner.sqlite" ] || fail 'the data is not in the home folder'
runs_once() { [ "$(cat /proc/[0-9]*/cmdline 2> /dev/null | tr '\0' ' ' | grep -o 'bin/console work' | wc -l)" = 1 ]; }
runs_once || fail 'the runner does not run'

# It notes the processes it started.
# shellcheck disable=SC2046
kill -KILL $(grep -oE '"[0-9]+":' "$HOME/.local/share/ticket-runner/serve.lock" | tr -d '":')
sleep 12
curl -fs -o /dev/null http://127.0.0.1:47800/ || fail 'the web server is not started again'
runs_once || fail 'the runner is not started again'

[[ $(ticket-runner) == *'already running at http://127.0.0.1:47800' ]] || fail 'a second copy does not say where the first one is'

kill -INT $server
wait $server || fail 'it does not stop cleanly'
! cat /proc/[0-9]*/comm 2> /dev/null | grep -q '^ticket-runner' || fail 'a process is left'
find "$HOME" -maxdepth 4 -not -path '*/frankenphp_*/*'
echo "Ticket Runner $VERSION works."
CONTAINER
