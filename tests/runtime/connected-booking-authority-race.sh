#!/usr/bin/env bash
# Two separate real WP-CLI/database sessions, synchronized while the winner holds its authority mutex.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
WP_CLI="${WP_CLI:-wp}"
: "${WP_ROOT:?disposable WP_ROOT required}"
DIR="$(mktemp -d)"; FIRST=""; SECOND=""; THIRD=""; FOURTH=""
fixture() { TZSEM_AUTHORITY_MODE="$1" TZSEM_AUTHORITY_FORM="${2:-0}" TZSEM_AUTHORITY_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/connected-booking-authority-race.php" --user=1; }
cleanup() { status=$?; if [ "$status" -ne 0 ]; then echo "FAIL connected authority race -- fixture outputs:"; for f in "$DIR"/{local-first,map-second,map-first,local-second}; do [ ! -f "$f" ] || cat "$f"; done; fi; [ -z "$FIRST" ] || fixture cleanup "$FIRST" >/dev/null 2>&1 || true; [ -z "$SECOND" ] || fixture cleanup "$SECOND" >/dev/null 2>&1 || true; [ -z "$THIRD" ] || fixture cleanup "$THIRD" >/dev/null 2>&1 || true; [ -z "$FOURTH" ] || fixture cleanup "$FOURTH" >/dev/null 2>&1 || true; rm -rf "$DIR"; }
trap cleanup EXIT
FIRST="$(fixture setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
SECOND="$(fixture setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
[ -n "$FIRST" ] && [ -n "$SECOND" ]
await_lock() { for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || return 0; sleep 0.05; done; echo 'FAIL authority concurrency marker'; exit 1; }
fixture local_hold "$FIRST" > "$DIR/local-first" & PID=$!
await_lock
fixture map "$FIRST" > "$DIR/map-second"
wait "$PID"
grep -qx 'TZSEM_AUTHORITY_LOCAL=success' "$DIR/local-first"
grep -qx 'TZSEM_AUTHORITY_MAP=refused' "$DIR/map-second"
fixture count "$FIRST" | grep -qx 'TZSEM_AUTHORITY_ROWS=1'
echo 'PASS connected authority race -- local transaction wins, mapping refused after live count'
rm "$DIR/locked"
fixture map_hold "$SECOND" > "$DIR/map-first" & PID=$!
await_lock
fixture local "$SECOND" > "$DIR/local-second"
wait "$PID"
grep -qx 'TZSEM_AUTHORITY_MAP=saved' "$DIR/map-first"
grep -qx 'TZSEM_AUTHORITY_LOCAL=failed' "$DIR/local-second"
fixture count "$SECOND" | grep -qx 'TZSEM_AUTHORITY_ROWS=0'
fixture rebind "$SECOND" | grep -qx 'TZSEM_AUTHORITY_MAP=refused'
fixture pin "$SECOND" | grep -qx 'TZSEM_AUTHORITY_PIN=verified'
echo 'PASS connected mapping pin -- changed form shape or email source fails closed, exact restoration accepted'
echo 'PASS connected authority race -- owner mapping wins, local write and rebind refused'

THIRD="$(fixture setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
FOURTH="$(fixture setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
[ -n "$THIRD" ] && [ -n "$FOURTH" ]
rm "$DIR/locked"
fixture pipeline_hold "$THIRD" > "$DIR/local-first" & PID=$!
await_lock
fixture map "$THIRD" > "$DIR/map-second"
wait "$PID"
grep -qx 'TZSEM_AUTHORITY_PIPELINE=success' "$DIR/local-first"
grep -qx 'TZSEM_AUTHORITY_MAP=refused' "$DIR/map-second"
fixture count "$THIRD" | grep -qx 'TZSEM_AUTHORITY_ROWS=1'
echo 'PASS pipeline authority race -- pending intake wins, mapping refused'
rm "$DIR/locked"
fixture map_hold "$FOURTH" > "$DIR/map-first" & PID=$!
await_lock
fixture pipeline "$FOURTH" > "$DIR/local-second"
wait "$PID"
grep -qx 'TZSEM_AUTHORITY_MAP=saved' "$DIR/map-first"
grep -qx 'TZSEM_AUTHORITY_PIPELINE=local_authority_unavailable' "$DIR/local-second"
fixture count "$FOURTH" | grep -qx 'TZSEM_AUTHORITY_ROWS=0'
echo 'PASS pipeline authority race -- map wins, no local pending row'
