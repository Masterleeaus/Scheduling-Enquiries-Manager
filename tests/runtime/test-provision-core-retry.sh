#!/usr/bin/env bash
# Exercise the actual provisioner with local command stubs; no DB/network.
set -euo pipefail
root="$(mktemp -d)"
trap 'rm -rf "$root"' EXIT
mkdir "$root/bin" "$root/plugin"
for cmd in mysql sleep; do printf '#!/bin/sh\nexit 0\n' > "$root/bin/$cmd"; done
cat > "$root/bin/wp" <<'EOF'
#!/usr/bin/env bash
set -eu
[ "$1" = --allow-root ]
path="${2#--path=}"
shift 2
printf '%s %s\n' "${1:-}" "${2:-}" >> "$STUB_DIR/calls"
if [ "$1 $2" = 'core download' ]; then
  [ "$3" = --version=6.6 ] && [ "$4" = --quiet ]
  [ -z "$(ls -A "$path")" ] || exit 99
  printf '%s\n' "$path" >> "$STUB_DIR/stages"
  count="$(wc -l < "$STUB_DIR/stages")"
  if [ "$count" -le "$STUB_FAILS" ]; then
    touch "$path/partial"
    exit 42
  fi
  mkdir -p "$path/wp-content/plugins" "$path/wp-includes"
  touch "$path/wp-load.php" "$path/wp-settings.php" "$path/wp-includes/version.php"
elif [ "$1 $2" = 'config create' ]; then
  [ -f "$path/wp-load.php" ] && [ ! -e "$path/partial" ]
fi
EOF
chmod +x "$root/bin/"*
export PATH="$root/bin:$PATH" WP_CLI="$root/bin/wp" TZSEM_RT_WP_VERSION=6.6
provision="$(dirname "${BASH_SOURCE[0]}")/provision-wp-site.sh"
export STUB_DIR="$root/success" STUB_FAILS=1
mkdir "$STUB_DIR"
bash "$provision" "$STUB_DIR/site" "$root/plugin" --multisite > "$STUB_DIR/output" 2> "$STUB_DIR/errors"
[ "$(wc -l < "$STUB_DIR/stages")" -eq 2 ]
[ "$(sort -u "$STUB_DIR/stages" | wc -l)" -eq 2 ]
[ "$(grep -cx 'config create' "$STUB_DIR/calls")" -eq 1 ]
[ "$(grep -cx 'core multisite-convert' "$STUB_DIR/calls")" -eq 1 ]
[ ! -e "$STUB_DIR/site/partial" ]
[ -z "$(find "$STUB_DIR/site" -name '.tzsem-core.*' -print)" ]
grep -q '^TZSEM_RT_WP_ROOT=' "$STUB_DIR/output"

export STUB_DIR="$root/failure" STUB_FAILS=3
mkdir "$STUB_DIR"
status=0
bash "$provision" "$STUB_DIR/site" "$root/plugin" --multisite > "$STUB_DIR/output" 2> "$STUB_DIR/errors" || status=$?
[ "$status" -eq 2 ]
[ "$(wc -l < "$STUB_DIR/stages")" -eq 3 ]
[ "$(sort -u "$STUB_DIR/stages" | wc -l)" -eq 3 ]
[ "$(wc -l < "$STUB_DIR/calls")" -eq 3 ]
[ -z "$(ls -A "$STUB_DIR/site")" ]
[ ! -s "$STUB_DIR/output" ]
grep -q 'wp core download or extraction failed after 3 attempts' "$STUB_DIR/errors"
echo 'PASS: core download retries with clean state and fails closed'
