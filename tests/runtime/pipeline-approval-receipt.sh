#!/usr/bin/env bash
# Disposable WP only, two separate WP processes on actual MariaDB.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
WP_CLI="${WP_CLI:-wp}"
: "${WP_ROOT:?disposable WP_ROOT required}"
DIR="$(mktemp -d)"; FORM=""; ID=""; OTHER=""; OTHER_ID=""; OVER=""; OVER_ID=""; BAD=""; BAD_ID=""
authority() { TZSEM_AUTHORITY_MODE="$1" TZSEM_AUTHORITY_FORM="${2:-0}" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/connected-booking-authority-race.php" --user=1; }
fixture() { TZSEM_APPROVAL_MODE="$1" TZSEM_AUTHORITY_FORM="$2" TZSEM_APPROVAL_ID="${3:-0}" TZSEM_AUTHORITY_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/pipeline-approval-receipt.php" --user=1; }
cleanup() { status=$?; if [ "$status" -ne 0 ]; then cat "$DIR"/first "$DIR"/second 2>/dev/null || true; fi; [ -z "$ID" ] || fixture cleanup "$FORM" "$ID" >/dev/null 2>&1 || true; [ -z "$OTHER_ID" ] || fixture cleanup "$OTHER" "$OTHER_ID" >/dev/null 2>&1 || true; [ -z "$FORM" ] || authority cleanup "$FORM" >/dev/null 2>&1 || true; [ -z "$OTHER" ] || authority cleanup "$OTHER" >/dev/null 2>&1 || true; [ -z "$OVER_ID" ] || fixture cleanup "$OVER" "$OVER_ID" >/dev/null 2>&1 || true; [ -z "$BAD_ID" ] || fixture cleanup "$BAD" "$BAD_ID" >/dev/null 2>&1 || true; [ -z "$OVER" ] || authority cleanup "$OVER" >/dev/null 2>&1 || true; [ -z "$BAD" ] || authority cleanup "$BAD" >/dev/null 2>&1 || true; rm -rf "$DIR"; }
trap cleanup EXIT
FORM="$(authority setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
ID="$(fixture pending "$FORM" | sed -n 's/^APPROVAL_ID=//p')"
[ -n "$FORM" ] && [ -n "$ID" ]
fixture snapshot "$FORM" "$ID" | grep -qx 'APPROVAL_SNAPSHOT=processed:Pending:0:0'
fixture approve_fail "$FORM" "$ID" | grep -qx 'APPROVAL_RESULT=confirmation_stage_failed'
fixture snapshot "$FORM" "$ID" | grep -qx 'APPROVAL_SNAPSHOT=processed:Pending:0:0'
echo 'PASS pipeline confirmation receipt failure rolls back status, state and notification'
fixture approve_hold "$FORM" "$ID" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep 0.05; done
test -f "$DIR/locked"
fixture approve "$FORM" "$ID" > "$DIR/second"
wait "$PID"
grep -qx 'APPROVAL_RESULT=success' "$DIR/first"
grep -qx 'APPROVAL_RESULT=bad_transition' "$DIR/second"
fixture snapshot "$FORM" "$ID" | grep -qx 'APPROVAL_SNAPSHOT=approved::1:1'
fixture approve "$FORM" "$ID" | grep -qx 'APPROVAL_RESULT=bad_transition'
fixture snapshot "$FORM" "$ID" | grep -qx 'APPROVAL_SNAPSHOT=approved::1:1'
echo 'PASS concurrent approvals commit exactly one immutable confirmation and notification'
OTHER="$(authority setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
OTHER_ID="$(fixture pending "$OTHER" | sed -n 's/^APPROVAL_ID=//p')"
fixture cancel "$OTHER" "$OTHER_ID"
fixture approve "$OTHER" "$OTHER_ID" | grep -qx 'APPROVAL_RESULT=bad_transition'
fixture snapshot "$OTHER" "$OTHER_ID" | grep -qx 'APPROVAL_SNAPSHOT=processed:Cancelled by customer:0:0'
echo 'PASS cancelled appointment cannot be restored or counted as approved'

OVER="$(authority setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
OVER_ID="$(fixture pending "$OVER" | sed -n 's/^APPROVAL_ID=//p')"
fixture overlap "$OVER" "$OVER_ID"
fixture approve "$OVER" "$OVER_ID" | grep -qx 'APPROVAL_RESULT=slot_taken'
fixture snapshot "$OVER" "$OVER_ID" | grep -qx 'APPROVAL_SNAPSHOT=processed:Pending:0:0'
echo 'PASS partial overlapping confirmed reservation prevents pipeline approval and receipt'
BAD="$(authority setup | sed -n 's/^TZSEM_AUTHORITY_FORM=//p')"
BAD_ID="$(fixture pending "$BAD" | sed -n 's/^APPROVAL_ID=//p')"
fixture malformed "$BAD" "$BAD_ID"
fixture approve "$BAD" "$BAD_ID" | grep -qx 'APPROVAL_RESULT=availability_unavailable'
fixture snapshot "$BAD" "$BAD_ID" | grep -qx 'APPROVAL_SNAPSHOT=processed:Pending:0:0'
echo 'PASS malformed stored reservation fails closed rather than appearing as an empty calendar'
