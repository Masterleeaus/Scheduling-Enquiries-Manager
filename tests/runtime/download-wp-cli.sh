#!/usr/bin/env bash
# Test/CI dependency only: never execute an HTTP error body as WP-CLI.
set -euo pipefail

dest="${1:?usage: download-wp-cli.sh /path/wp-cli.phar}"
[[ "$dest" == *.phar ]] || { echo "WP-CLI destination must end in .phar" >&2; exit 2; }
mkdir -p "$(dirname "$dest")"
tmp="$(mktemp "${dest%.phar}.XXXXXX.phar")"
trap 'rm -f -- "$tmp"' EXIT

curl --fail --silent --show-error --location --retry 3 --retry-max-time 75 --connect-timeout 10 --max-time 30 \
  -o "$tmp" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
php -r '$phar = new Phar($argv[1]); if (count($phar) < 1) exit(1);' "$tmp"
mv -f -- "$tmp" "$dest"
