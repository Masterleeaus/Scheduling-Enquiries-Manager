#!/usr/bin/env bash
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"; WP_CLI="${WP_CLI:-wp}"
: "${WP_ROOT:?disposable WP_ROOT required}"
DIR="$(mktemp -d)"; F=""; G=""; H=""; F_ID=""; G_ID=""; H_ID=""
base(){ TZSEM_STATUS_MODE="$1" TZSEM_STATUS_FORM="${2:-0}" TZSEM_STATUS_ID="${3:-0}" TZSEM_STATUS_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/local-status-authority.php" --user=1; }
worker(){ TZSEM_WORKER_MODE="$1" TZSEM_STATUS_FORM="$2" TZSEM_STATUS_ID="$3" TZSEM_WORKER_REV="${4:-}" TZSEM_STATUS_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/automation-pending-revision.php" --user=1; }
cleanup(){ status=$?; if [ "$status" -ne 0 ]; then cat "$DIR"/first "$DIR"/second 2>/dev/null || true; fi
 if [ -n "$F_ID" ] && [ -f "$DIR/locked.active" ]; then worker restore_active "$F" "$F_ID" >/dev/null 2>&1 || true; fi
 for pair in "$F:$F_ID" "$G:$G_ID" "$H:$H_ID"; do form=${pair%:*}; id=${pair#*:}; [ -z "$id" ] || worker clean_timer "$form" "$id" >/dev/null 2>&1 || true; [ -z "$form" ] || base cleanup "$form" >/dev/null 2>&1 || true; done; rm -rf "$DIR"; }
trap cleanup EXIT
F="$(base setup | sed -n 's/^STATUS_FORM=//p')"; ID="$(base create "$F" | sed -n 's/^STATUS_ID=//p')"; REV="$(worker revision "$F" "$ID" | sed -n 's/^WORKER_REV=//p')"
F_ID="$ID"; worker save_active "$F" "$ID"; worker setting_on "$F" "$ID"
base admin "$F" "$ID" | grep -qx 'STATUS_RESULT=changed'
worker cancel "$F" "$ID" "$REV" > "$DIR/first"; grep -qx 'WORKER_RESULT=refused' "$DIR/first";grep -qx 'WORKER_HOOKS=0' "$DIR/first"
base snapshot "$F" "$ID" | grep -qx 'STATUS_SNAPSHOT=:1:0'
echo 'PASS stale scanned Pending revision cannot cancel a newly approved booking or erase confirmation'
G="$(base setup | sed -n 's/^STATUS_FORM=//p')"; ID="$(base create "$G" | sed -n 's/^STATUS_ID=//p')"; REV="$(worker revision "$G" "$ID" | sed -n 's/^WORKER_REV=//p')"
G_ID="$ID"; worker setting_on "$G" "$ID"
worker edit "$G" "$ID"
worker cancel "$G" "$ID" "$REV" > "$DIR/first"; grep -qx 'WORKER_RESULT=refused' "$DIR/first";grep -qx 'WORKER_HOOKS=0' "$DIR/first"
base snapshot "$G" "$ID" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
REV="$(worker revision "$G" "$ID" | sed -n 's/^WORKER_REV=//p')"
worker setting_off "$G" "$ID"
worker cancel "$G" "$ID" "$REV" > "$DIR/first"; grep -qx 'WORKER_RESULT=refused' "$DIR/first";grep -qx 'WORKER_HOOKS=0' "$DIR/first"
base snapshot "$G" "$ID" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
echo 'PASS exact revision mismatch on an edited Pending booking and current Off both refuse without hooks'
worker setting_on "$G" "$ID"
# Worker starts while another request owns capacity. The owner extends the
# timer while it waits; exact booking payload has not changed, but authority did.
rm -f "$DIR/locked"
worker capacity_hold "$G" "$ID" > "$DIR/first" & LOCK_PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep .05; done; test -f "$DIR/locked"
worker wait_cancel "$G" "$ID" "$REV" > "$DIR/second" & WORKER_PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked.waiting" ] || break; sleep .05; done; test -f "$DIR/locked.waiting"
worker timer_extend "$G" "$ID"
wait "$LOCK_PID"; wait "$WORKER_PID"
grep -qx 'WORKER_RESULT=refused' "$DIR/second";grep -qx 'WORKER_HOOKS=0' "$DIR/second"
base snapshot "$G" "$ID" | grep -qx 'STATUS_SNAPSHOT=Pending:0:0'
echo 'PASS timer extension while worker waits prevents a stale automatic cancellation'
worker timer_short "$G" "$ID"
rm -f "$DIR/locked"
worker hold "$G" "$ID" "$REV" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep .05; done; test -f "$DIR/locked"
worker cancel "$G" "$ID" "$REV" > "$DIR/second"; wait "$PID"
grep -qx 'WORKER_RESULT=changed' "$DIR/first";grep -qx 'WORKER_HOOKS=1' "$DIR/first";grep -qx 'WORKER_RESULT=refused' "$DIR/second";grep -qx 'WORKER_HOOKS=0' "$DIR/second"
base snapshot "$G" "$ID" | grep -qx 'STATUS_SNAPSHOT=Cancelled:0:0'
base snapshot "$G" "$ID" | grep -qx 'STATUS_CANCEL_RECEIPTS=1'
echo 'PASS concurrent workers with same exact revision produce one cancellation hook and receipt, zero confirmation receipts'
H="$(base setup | sed -n 's/^STATUS_FORM=//p')";ID="$(base multi "$H" | sed -n 's/^STATUS_ID=//p')"
H_ID="$ID"; worker setting_on "$H" "$ID"
base admin_first "$H" "$ID" | grep -qx 'STATUS_RESULT=changed'
REV="$(worker revision "$H" "$ID" | sed -n 's/^WORKER_REV=//p')"
worker cancel "$H" "$ID" "$REV" > "$DIR/first";grep -qx 'WORKER_RESULT=refused' "$DIR/first";grep -qx 'WORKER_HOOKS=0' "$DIR/first"
base snapshot "$H" "$ID" | grep -qx 'STATUS_SNAPSHOT=:0:0'
base snapshot "$H" "$ID" | grep -qx 'STATUS_SECOND=Pending'
worker restore_active "$F" "$F_ID"
worker clean_timer "$F" "$F_ID"; worker clean_timer "$G" "$G_ID"; worker clean_timer "$H" "$H_ID"
echo 'PASS mixed approved and Pending booking is not automatically cancelled even at exact current revision'
