#!/usr/bin/env bash
# Checks a built program the way a new user meets it: installed with install.sh, on a system without PHP, and with the
# oldest glibc it supports. The checksum has to be next to the program.
#
#   packaging/smoke-test.sh <program> <version>
set -euo pipefail

program=$(realpath "${1:?Give the program}")
version=${2:?Give the version it must have}

docker run --rm --init --user 1000:1000 -e HOME=/tmp/home -e VERSION="${version#v}" -e APP_ENV=dev \
    -v "$(dirname "$program"):/releases/v${version#v}:ro" -v "$(realpath "$(dirname "$0")/../install.sh"):/install.sh:ro" \
    -e TICKET_RUNNER_DOWNLOADS=file:///releases -i almalinux:8 bash -euo pipefail <<'CONTAINER'
fail() { echo "FAILED: $*" >&2; exit 1; }
mkdir "$HOME"
cd "$HOME"

! command -v php || fail 'this system has PHP, so it proves nothing'
sh /install.sh --version "$VERSION" || fail 'it does not install'
export PATH="$HOME/.local/bin:$PATH"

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

# There is no systemd here, so this only shows that the service would start the right program.
mkdir "$HOME/stub"
printf '#!/bin/sh\n' > "$HOME/stub/systemctl"
chmod +x "$HOME/stub/systemctl"
PATH="$HOME/stub:$PATH" ticket-runner autostart on > /dev/null || fail 'it cannot be set to start at login'
grep -q "^ExecStart=\"$HOME/.local/bin/ticket-runner\" serve" "$HOME/.config/systemd/user/ticket-runner.service" || fail 'the service starts something else'

kill -INT $server
wait $server || fail 'it does not stop cleanly'
! cat /proc/[0-9]*/comm 2> /dev/null | grep -q '^ticket-runner' || fail 'a process is left'

# A stand-in for a newer program shows that this one can replace itself.
mkdir -p "$HOME/newer/v99.0.0"
(
    cd "$HOME/newer/v99.0.0"
    printf '#!/bin/sh\n[ "$1" != --version ] || echo Ticket Runner 99.0.0\n' > ticket-runner-linux-x86_64
    sha256sum ticket-runner-linux-x86_64 > ticket-runner-linux-x86_64.sha256
)
TICKET_RUNNER_DOWNLOADS="file://$HOME/newer" ticket-runner update v99.0.0 || fail 'it cannot update itself'
[ "$(ticket-runner --version)" = 'Ticket Runner 99.0.0' ] || fail 'the update did not replace the program'

PATH="$HOME/stub:$PATH" sh /install.sh --uninstall
[ ! -e "$HOME/.local/bin/ticket-runner" ] && [ -f "$HOME/.local/share/ticket-runner/ticket-runner.sqlite" ] || fail 'uninstalling is wrong'
echo "Ticket Runner $VERSION works."
CONTAINER
