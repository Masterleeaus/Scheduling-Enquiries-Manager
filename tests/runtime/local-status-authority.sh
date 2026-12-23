#!/usr/bin/env bash
# Actual concurrent admin/Invoicing status requests against disposable WordPress/MariaDB.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"; WP_CLI="${WP_CLI:-wp}"
: "${WP_ROOT:?disposable WP_ROOT required}"
DIR="$(mktemp -d)"; F=""; C=""
run() { TZSEM_STATUS_MODE="$1" TZSEM_STATUS_FORM="${2:-0}" TZSEM_STATUS_ID="${3:-0}" TZSEM_STATUS_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/local-status-authority.php" --user=1; }
cleanup() { status=$?; if [ "$status" -ne 0 ]; then cat "$DIR"/first "$DIR"/second 2>/dev/null || true; fi; [ -z "$F" ] || run cleanup "$F" >/dev/null 2>&1 || true; [ -z "$C" ] || run cleanup "$C" >/dev/null 2>&1 || true; rm -rf "$DIR"; }
trap cleanup EXIT
F="$(run setup | sed -n 's/^STATUS_FORM=//p')"; ID="$(run create "$F" | sed -n 's/^STATUS_ID=//p')"; test -n "$ID"
run api_fail "$F" "$ID" | grep -qx 'STATUS_RESULT=tzsem_receipt'
run snapshot "$F" "$ID" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
echo 'PASS approval receipt failure rolls back invoicing audit and booking status'
run api_hold "$F" "$ID" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep 0.05; done; test -f "$DIR/locked"
run admin "$F" "$ID" > "$DIR/second"
wait "$PID"
grep -qx 'STATUS_RESULT=changed' "$DIR/first"; grep -qx 'STATUS_RESULT=refused' "$DIR/second"
run snapshot "$F" "$ID" | grep -qx 'STATUS_SNAPSHOT=:1:1'
OLD="$(run snapshot "$F" "$ID" | sed -n 's/^STATUS_RECEIPT_TIME=//p')"
run admin_pending "$F" "$ID" | grep -qx 'STATUS_RESULT=changed'
run admin "$F" "$ID" | grep -qx 'STATUS_RESULT=changed'
run snapshot "$F" "$ID" | grep -qx 'STATUS_SNAPSHOT=:1:1'
test "$OLD" = "$(run snapshot "$F" "$ID" | sed -n 's/^STATUS_RECEIPT_TIME=//p')"
echo 'PASS concurrent admin/invoicing approval creates one immutable receipt and audit; reapproval preserves receipt'
OVER="$(run overlap "$F" | sed -n 's/^STATUS_ID=//p')"
run admin "$F" "$OVER" | grep -qx 'STATUS_RESULT=refused'
run api "$F" "$OVER" | grep -qx 'STATUS_RESULT=tzsem_capacity'
run snapshot "$F" "$OVER" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
echo 'PASS conflicting pending appointment cannot be approved by either owner path'
C="$(run setup | sed -n 's/^STATUS_FORM=//p')"
CLOSED="$(run closed "$C" | sed -n 's/^STATUS_ID=//p')"
run api "$C" "$CLOSED" | grep -qx 'STATUS_RESULT=tzsem_capacity'
CANCELLED="$(run cancelled "$C" | sed -n 's/^STATUS_ID=//p')"
run api "$C" "$CANCELLED" | grep -qx 'STATUS_RESULT=tzsem_released'
run admin "$C" "$CANCELLED" | grep -qx 'STATUS_RESULT=refused'
run snapshot "$C" "$CANCELLED" | grep -qx 'STATUS_SNAPSHOT=Cancelled:0:0'
echo 'PASS closed-hours approval and released booking revival both fail closed'

PIPE="$(run pipeline "$C" | sed -n 's/^STATUS_ID=//p')"
run api "$C" "$PIPE" | grep -qx 'STATUS_RESULT=tzsem_pipeline'
run admin "$C" "$PIPE" | grep -qx 'STATUS_RESULT=refused'
run snapshot "$C" "$PIPE" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
echo 'PASS pipeline-owned pending request cannot bypass the pipeline approval authority'
run admin_cancel "$C" "$CLOSED" | grep -qx 'STATUS_RESULT=changed'
run snapshot "$C" "$CLOSED" | grep -qx 'STATUS_SNAPSHOT=Cancelled:0:0'
run snapshot "$C" "$CLOSED" | grep -qx 'STATUS_CANCEL_RECEIPTS=1'
MULTI="$(run multi "$C" | sed -n 's/^STATUS_ID=//p')"
run admin_first "$C" "$MULTI" | grep -qx 'STATUS_RESULT=changed'
run snapshot "$C" "$MULTI" | grep -qx 'STATUS_SNAPSHOT=:0:0'
run snapshot "$C" "$MULTI" | grep -qx 'STATUS_SECOND=Pending'
run admin_second "$C" "$MULTI" | grep -qx 'STATUS_RESULT=changed'
run snapshot "$C" "$MULTI" | grep -qx 'STATUS_SNAPSHOT=:1:0'
run snapshot "$C" "$MULTI" | grep -qx 'STATUS_SECOND='
echo 'PASS partial multi-appointment approval counts only after every appointment is approved; cancellation remains functional'

run policy "$C" "$MULTI" | grep -qx 'STATUS_POLICY=verified'
echo 'PASS invoicing default status uses the booking calendar and refuses ambiguous no-booking policy'
