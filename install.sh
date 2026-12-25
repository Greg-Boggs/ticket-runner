#!/bin/sh
# Installs Ticket Runner for the current user, or removes it. It needs no administrator rights.
#
#   curl -fsSL https://raw.githubusercontent.com/Greg-Boggs/ticket-runner/main/install.sh | sh
#   curl -fsSL https://raw.githubusercontent.com/Greg-Boggs/ticket-runner/main/install.sh | sh -s -- --uninstall
#
# Options: --version v0.1.0   Install this version instead of the latest
#          --uninstall        Remove the program, and keep your data
#          --uninstall --data Remove the program and your data
set -eu

repository=Greg-Boggs/ticket-runner
file=ticket-runner-linux-x86_64
# Only the tests change this.
downloads=${TICKET_RUNNER_DOWNLOADS:-https://github.com/$repository/releases/download}

fail() {
    echo "$*" >&2
    exit 1
}

fetch() { # <address> <file>
    if command -v curl > /dev/null; then
        curl -fL --retry 3 --progress-bar -o "$2" "$1"
    elif command -v wget > /dev/null; then
        wget -q -O "$2" "$1"
    else
        fail 'This needs curl or wget. Install one of them first.'
    fi
}

latest() {
    # Until there is a finished release, the newest test release will do.
    for address in releases/latest 'releases?per_page=1'; do
        if fetch "https://api.github.com/repos/$repository/$address" "$work/release" 2> /dev/null; then
            found=$(sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' "$work/release" | head -n 1)
            [ -z "$found" ] || { echo "$found"; return; }
        fi
    done
    fail 'Could not find out the latest version. Check your connection, or try again in an hour.'
}

install() {
    [ "$(uname -s)" = Linux ] && [ "$(uname -m)" = x86_64 ] || fail 'There is only a program for Linux on x86_64 computers so far.'
    mkdir -p "$bin"
    # In the same folder, so that the last step is a rename and there is never half a program.
    work=$(mktemp -d "$bin/.ticket-runner.XXXXXX")
    trap 'rm -rf "$work"' EXIT
    trap 'exit 1' INT TERM HUP

    [ -n "$version" ] || version=$(latest)
    echo "Downloading Ticket Runner $version"
    fetch "$downloads/$version/$file" "$work/$file" || fail "Could not download $version. Is there such a version?"
    fetch "$downloads/$version/$file.sha256" "$work/$file.sha256" 2> /dev/null || fail 'Could not download the checksum. Nothing was installed.'
    (cd "$work" && sha256sum -c "$file.sha256" > /dev/null 2>&1) || fail 'The download does not match its checksum. Nothing was installed. Try again.'

    chmod 755 "$work/$file"
    says=$("$work/$file" --version) || fail 'The program does not start on this computer. It needs glibc 2.28 or newer. Nothing was installed.'
    mv -f "$work/$file" "$bin/ticket-runner"
    echo "Installed $says in $bin"

    case ":$PATH:" in
        *":$bin:"*) echo 'Start it with: ticket-runner' ;;
        *)
            echo "Start it with: $bin/ticket-runner"
            echo "To start it as \"ticket-runner\", add $bin to your PATH. On many systems it is enough to log out and in again."
            ;;
    esac
    echo 'To start it each time you log in: ticket-runner autostart on'
}

uninstall() {
    unit=${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user/ticket-runner.service
    if [ -f "$unit" ]; then
        systemctl --user disable --now ticket-runner.service 2> /dev/null || true
        rm -f "$unit"
        systemctl --user daemon-reload 2> /dev/null || true
    fi
    data=${TICKET_RUNNER_DATA:-${XDG_DATA_HOME:-$HOME/.local/share}/ticket-runner}
    if [ -f "$data/serve.lock" ] && command -v flock > /dev/null && ! flock -n "$data/serve.lock" true; then
        fail 'Ticket Runner is running. Stop it with Ctrl+C first.'
    fi
    rm -f "$bin/ticket-runner"
    rm -rf "${XDG_CACHE_HOME:-$HOME/.cache}/ticket-runner"
    echo 'Ticket Runner is removed.'
    if [ -n "$with_data" ]; then
        # Only its own files, in case the folder was chosen by hand and has other things in it.
        rm -f "$data"/ticket-runner.sqlite* "$data/setup.lock" "$data/serve.lock" "$data/runner.lock"
        rmdir "$data" 2> /dev/null || true
        echo 'Your data is removed too. Nothing changed in T3 Code or on GitHub.'
    elif [ -d "$data" ]; then
        echo "Your data is still in $data"
    fi
}

# All of it is read before anything runs, so a broken connection cannot run half a script.
main() {
    version='' remove='' with_data=''
    while [ $# -gt 0 ]; do
        case $1 in
            --version) version=${2:?Give a version}; version=v${version#v}; shift ;;
            --uninstall) remove=yes ;;
            --data) with_data=yes ;;
            *) fail "There is no option \"$1\"." ;;
        esac
        shift
    done
    bin=$HOME/.local/bin
    if [ -n "$remove" ]; then
        uninstall
    elif [ -n "$with_data" ]; then
        fail '--data only goes with --uninstall.'
    else
        install
    fi
}

main "$@"
