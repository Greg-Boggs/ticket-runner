#!/usr/bin/env bash
# The part of build.sh that runs inside FrankenPHP's build image.
set -euo pipefail

cd /go/src/app
./build-static.sh
program=/out/ticket-runner-linux-x86_64
cp /tmp/built/frankenphp-linux-x86_64 "$program"

# Collect the license of everything inside the program, from the sources it was just built from.
missing=0
add() { # <name> <folder> [how deep to look]
    local files
    files=$([ ! -d "$2" ] || find "$2" -maxdepth "${3:-1}" -type f \( -iname 'licen[sc]e' -o -iname unlicense -o -iname 'licen[sc]e[.-]*' -o -iname 'licenses' -o -iname 'copying*' -o -iname 'copyright' -o -iname 'notice*' -o -iname 'README.REDIST.BINS' \) \
        -not -name '*.go' -not -name '*.html' -not -name '*.rtf' -not -path '*/tests/*' | sort)
    if [ -z "$files" ]; then
        echo "No license found for $1 in $2" >&2
        missing=1
        return
    fi
    while IFS= read -r file; do
        printf '\n\n================================================================================\n%s: %s\n================================================================================\n\n' "$1" "${file#"${2%/}/"}"
        cat "$file"
    done <<< "$files"
}
{
    echo 'Ticket Runner is under the GNU General Public License, version 3. See LICENSE.'
    echo 'The program also contains the software below, each under its own license.'
    echo 'SQLite is in it too. It is in the public domain, and has no license.'
    add PHP dist/source/php-src 6
    for folder in dist/source/*/; do
        name=$(basename "$folder")
        case $name in php-src | sqlite) ;; *) add "$name" "$folder" ;; esac
    done
    for folder in /embed/vendor/*/*/; do
        name=${folder#/embed/vendor/}
        [ "$name" = composer/composer/ ] || add "${name%/}" "$folder"
    done
    add FrankenPHP /go/src/app
    go=/opt/spc-pkgroot/go-xcaddy
    add Go "$go"
    export GOPATH=$go/go
    # Our launcher and FrankenPHP itself come from folders, not from a download.
    "$go/bin/go" version -m "$program" | awk '$1 == "dep" { print $2 "@" $3 }' | grep -vE '^(app\.local/|github\.com/dunglas/frankenphp[/@])' > /tmp/modules
    # The builder leaves the modules packed. This unpacks them.
    (cd /tmp && xargs "$go/bin/go" mod download < /tmp/modules)
    while read -r module; do
        # Go writes a capital letter in a folder name as "!" and the small letter.
        add "$module" "$GOPATH/pkg/mod/$(sed 's/[A-Z]/!\l&/g' <<< "$module")"
    done < /tmp/modules
    [ $missing = 0 ]
} > /out/THIRD-PARTY-LICENSES.txt
chown "$OWNER" /out/*
