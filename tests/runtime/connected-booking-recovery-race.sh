#!/usr/bin/env bash
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"; WP_CLI="${WP_CLI:-wp}"; : "${WP_ROOT:?disposable WP_ROOT required}"
export TZSEM_RECOVERY_RACE_DIR="$(mktemp -d)"; export TZSEM_RECOVERY_RACE_TOKEN=""; export TZSEM_RECOVERY_RACE_MODE=""
fixture() { TZSEM_RECOVERY_RACE_SIDE="$1" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/connected-booking-recovery-race.php" --user=1; }
cleanup() { [ -z "$TZSEM_RECOVERY_RACE_TOKEN" ] || fixture clean >/dev/null 2>&1 || true; rm -rf "$TZSEM_RECOVERY_RACE_DIR"; }; trap cleanup EXIT
for mode in cron_race insert_race; do
  export TZSEM_RECOVERY_RACE_MODE="$mode" TZSEM_RECOVERY_RACE_TOKEN="$(php -r 'echo bin2hex(random_bytes(32));')"
  rm -f "$TZSEM_RECOVERY_RACE_DIR"/{first,second,first.log,second.log}
  if [ "$mode" = insert_race ]; then fixture prepare; fi
  fixture first > "$TZSEM_RECOVERY_RACE_DIR/first.log" & P1=$!
  fixture second > "$TZSEM_RECOVERY_RACE_DIR/second.log" & P2=$!
  wait "$P1"; wait "$P2"
  cat "$TZSEM_RECOVERY_RACE_DIR/first.log" "$TZSEM_RECOVERY_RACE_DIR/second.log"
  grep -qx 'FIRST_REMEMBER=accepted' "$TZSEM_RECOVERY_RACE_DIR/first.log"
  grep -qx 'SECOND_REMEMBER=refused' "$TZSEM_RECOVERY_RACE_DIR/second.log"
  fixture status | grep -qx 'RECOVERY_ORIGINAL_RETAINED=1'
  fixture clean
  echo "PASS recovery token $mode -- original retained, competing changed payload refused, expiry retained"
done
