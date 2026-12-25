#!/usr/bin/env bash
# Builds the single program for Linux, with PHP built in. Needs Docker, and takes about 15 minutes.
#
#   packaging/build.sh <version> <output folder>
#
# It builds the last commit, not your uncommitted changes. To build again faster, set BUILD_CACHE to the name of a
# Docker volume. GITHUB_TOKEN is optional, and avoids GitHub's download limits.
set -euo pipefail

version=${1:?Give a version, such as 0.1.0}
version=${version#v}
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "\"$version\" is not a version such as 0.1.0." >&2; exit 1; }
mkdir -p "${2:?Give an output folder}"
out=$(cd "$2" && pwd)
root=$(cd "$(dirname "$0")/.." && pwd)

frankenphp=1.14.3
image=dunglas/frankenphp:static-builder-gnu-$frankenphp@sha256:f58c92257f913a00f5a9b8224d06dfdd5e8a7cac8c7dc7c2aedda7c11c6e63a7
# PHP 8.6 is the first PHP with a license that fits with the GPL.
php=8.6

app=$(mktemp -d)
trap 'rm -rf "$app"' EXIT
chmod 755 "$app"
git -C "$root" archive HEAD bin config migrations public src templates .env LICENSE install.sh composer.json composer.lock symfony.lock | tar -x -C "$app"
sed -i 's/^APP_ENV=.*/APP_ENV=prod/' "$app/.env"
echo "$version" > "$app/VERSION"
cp "$root/packaging/php.ini" "$app/"
docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$app:/app" composer:2 \
    install --no-dev --classmap-authoritative --no-scripts --no-interaction --no-progress --ignore-platform-reqs

docker pull --quiet "$image"
docker run --rm \
    -v "$app:/embed:ro" -v "$root/packaging:/packaging:ro" -v "$out:/out" \
    ${BUILD_CACHE:+-v "$BUILD_CACHE:/go/src/app/dist"} \
    -e GITHUB_TOKEN -e TICKET_RUNNER_BUILDING=1 -e OWNER="$(id -u):$(id -g)" \
    -e EMBED=/embed -e OUTPUT_DIR=/tmp/built -e PHP_VERSION=$php \
    -e PHP_EXTENSIONS=ctype,filter,iconv,mbstring,opcache,pcntl,pdo_sqlite,posix,session,tokenizer,xml \
    -e PHP_EXTENSION_LIBS=brotli,watcher \
    -e XCADDY_ARGS="--with github.com/dunglas/caddy-cbrotli --with app.local/launcher=/packaging/launcher" \
    "$image" /packaging/in-container.sh

cp "$root/LICENSE" "$out/LICENSE"
(cd "$out" && sha256sum ticket-runner-linux-x86_64 > ticket-runner-linux-x86_64.sha256)
ls -lh "$out"
