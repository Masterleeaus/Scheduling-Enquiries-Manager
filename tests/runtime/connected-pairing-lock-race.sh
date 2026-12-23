#!/usr/bin/env bash
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"; WP_CLI="${WP_CLI:-wp}"; : "${WP_ROOT:?disposable WP_ROOT required}"
export TZSEM_PAIR_LOCK_DIR="$(mktemp -d)" TZSEM_PAIR_LOCK_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
fixture() { TZSEM_PAIR_LOCK_SIDE="$1" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/connected-pairing-lock-race.php" --user=1; }
cleanup() { unset TZSEM_PAIR_LOCK_SECRET; fixture clean >/dev/null 2>&1 || true; rm -rf "$TZSEM_PAIR_LOCK_DIR"; }; trap cleanup EXIT
fixture prepare
fixture first > "$TZSEM_PAIR_LOCK_DIR/first.log" & P1=$!
for n in $(seq 1 100); do [ ! -f "$TZSEM_PAIR_LOCK_DIR/first" ] || break; sleep 0.05; done
[ -f "$TZSEM_PAIR_LOCK_DIR/first" ]
sleep 1.25
fixture second > "$TZSEM_PAIR_LOCK_DIR/second.log" & P2=$!
wait "$P1";wait "$P2"
cat "$TZSEM_PAIR_LOCK_DIR/first.log" "$TZSEM_PAIR_LOCK_DIR/second.log"
grep -qx 'FIRST_PAIR=paired' "$TZSEM_PAIR_LOCK_DIR/first.log";grep -qx 'SECOND_PAIR=busy' "$TZSEM_PAIR_LOCK_DIR/second.log"
[ -f "$TZSEM_PAIR_LOCK_DIR/first-transport" ];[ ! -f "$TZSEM_PAIR_LOCK_DIR/second-transport" ]
fixture status | grep -qx 'PAIR_FINAL_COMPANY=A'; fixture status | grep -qx 'PAIR_LOCK=none'
echo 'PASS pairing distinct-code race -- one transport and one binding, second busy'
fixture lost_lease | grep -qx 'LOST_LEASE_PAIR=busy'; fixture status | grep -qx 'PAIR_FINAL_COMPANY=A'; fixture status | grep -qx 'PAIR_LOCK=present'
echo 'PASS pairing old owner cannot save or delete successor lease'
fixture clear_successor; fixture seed_stale
fixture failed | grep -qx 'FAILED_PAIR=offline'; fixture status | grep -qx 'PAIR_LOCK=none'; fixture status | grep -qx 'PAIR_FINAL_COMPANY=A'
fixture retry | grep -qx 'RETRY_PAIR=paired'; fixture status | grep -qx 'PAIR_FINAL_COMPANY=B'; fixture status | grep -qx 'PAIR_LOCK=none'
echo 'PASS pairing expired lock takeover, failed transport release, explicit retry'
