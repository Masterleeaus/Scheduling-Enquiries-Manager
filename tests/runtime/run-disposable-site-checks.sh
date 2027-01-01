#!/usr/bin/env bash
# Runs the opt-in "disposable site" harnesses in tests/runtime that CI did not run before (#663). Each harness
# refuses to start unless its own environment flag is set, so on their own they were never executed. This driver
# sets those flags, starts the two-process races, and checks the outcome each race promises.
#
#   WP_DIR=/path/to/disposable/wp WP_CLI=/path/to/wp-cli.phar bash tests/runtime/run-disposable-site-checks.sh
#   ... bash tests/runtime/run-disposable-site-checks.sh --destructive   (last on the site: destructive uninstall)
#
# Without --destructive: timed notice authority, timed notice attempt race and lost-ACK faults, enquiry dedupe race,
# enquiry dedupe lost lock, urgent alert race, owner plan check, waitlist history display. With --destructive: only
# the timed notice uninstall check, which runs the plugin's destructive uninstall. Use a throwaway site only.
# Output: PASS/FAIL lines (each harness's own lines, then one line per check here). Exit 1 on any failure.
set -u
: "${WP_DIR:?disposable WP_DIR required}" "${WP_CLI:?WP CLI phar required}"
root=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fails=0
pass() { echo "PASS $1"; }
fail() { echo "FAIL $1"; fails=$((fails + 1)); }
wp() { php "$WP_CLI" --allow-root --path="$WP_DIR" "$@"; }
# One harness in one process. Prints its output and leaves it in $work/<name>.out; returns its exit status.
run_one() {
  local name="$1"; shift
  env "$@" php "$WP_CLI" --allow-root --path="$WP_DIR" eval-file "$root/$name.php" --user=1 > "$work/$name.out" 2>&1
  local rc=$?
  cat "$work/$name.out"
  return $rc
}
# Two workers of one harness started together; worker output in $work/<tag>-a.out and -b.out, status in .rc.
run_pair() {
  local name="$1" tag="$2" var="$3"; shift 3
  local w
  for w in a b; do
    ( env "$@" "$var=$w" php "$WP_CLI" --allow-root --path="$WP_DIR" eval-file "$root/$name.php" --user=1 > "$work/$tag-$w.out" 2>&1; echo $? > "$work/$tag-$w.rc" ) &
  done
  wait
  cat "$work/$tag-a.out" "$work/$tag-b.out"
}
summary_clean() { grep -qE '^Summary: [1-9][0-9]* passed, 0 failed' "$work/$1.out"; }

if [ "${1:-}" = "--destructive" ]; then
  if run_one timed-notice-uninstall-runtime TZSEM_TIMED_NOTICE_DISPOSABLE=true && [ "$(grep -c '^PASS ' "$work/timed-notice-uninstall-runtime.out")" -eq 2 ]; then
    pass "disposable: ordinary uninstall keeps timed notice markers, destructive uninstall removes only the plugin's"
  else
    fail "disposable: timed notice uninstall check"
  fi
  echo "Summary (disposable-site-checks --destructive): $fails failed"
  [ "$fails" -eq 0 ]
  exit
fi

# 1. Timed notices bound to the current booking window (#655). Waits for one real due minute, so it takes a few minutes.
if run_one timed-notice-authority-runtime TZSEM_TIMED_NOTICE_DISPOSABLE=true && summary_clean timed-notice-authority-runtime; then
  pass "disposable: timed notice authority checks ran clean"
else
  fail "disposable: timed notice authority checks"
fi

# 2. Two processes claim one timed notice attempt: exactly one wins, then the lost-acknowledgement faults hold.
d="$work/attempt"; mkdir "$d"
run_pair timed-notice-attempt-race attempt TZSEM_ATTEMPT_MODE TZSEM_TIMED_NOTICE_DISPOSABLE=true "TZSEM_ATTEMPT_DIR=$d"
won=$(cat "$work/attempt-a.out" "$work/attempt-b.out" | grep -c '^ATTEMPT_WON=1$')
if [ "$(cat "$work/attempt-a.rc")" = 0 ] && [ "$(cat "$work/attempt-b.rc")" = 0 ] && [ "$won" -eq 1 ]; then
  pass "disposable: two processes claiming one timed notice attempt give exactly one winner"
else
  fail "disposable: timed notice attempt race (winners=$won)"
fi
if run_one timed-notice-attempt-race TZSEM_TIMED_NOTICE_DISPOSABLE=true TZSEM_ATTEMPT_MODE=fault "TZSEM_ATTEMPT_DIR=$d" && grep -q '^TIMED_NOTICE_ATTEMPT_RACE_OK$' "$work/timed-notice-attempt-race.out"; then
  pass "disposable: lost acknowledgements on the attempt claim and acceptance neither hand off nor retry"
else
  fail "disposable: timed notice attempt lost-acknowledgement faults"
fi

# 3. Two identical enquiries received at the same moment are stored once (#652).
d="$work/dedupe"; mkdir "$d"; tag="dedupe-$(date +%s)-$$"
run_pair enquiry-dedupe-race-runtime dedupe TZSEM_DEDUPE_WORKER TZSEM_DEDUPE_DISPOSABLE=true "TZSEM_DEDUPE_FIXTURE_DIR=$d" "TZSEM_DEDUPE_TAG=$tag"
ida=$(cat "$d/id-a" 2>/dev/null); idb=$(cat "$d/id-b" 2>/dev/null)
rows=$(TZSEM_DEDUPE_EMAIL="$tag@example.test" wp eval 'global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE email=%s", TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES ), getenv( "TZSEM_DEDUPE_EMAIL" ) ) );' --user=1 2>/dev/null)
if [ "$(cat "$work/dedupe-a.rc")" = 0 ] && [ "$(cat "$work/dedupe-b.rc")" = 0 ] && [ -n "$ida" ] && [ "$ida" = "$idb" ] && [ "$rows" = 1 ]; then
  pass "disposable: two identical enquiries at the same moment are stored once and both get its id"
else
  fail "disposable: enquiry dedupe race (ids $ida/$idb, rows $rows)"
fi

# 4. An enquiry whose intake lock is lost just before the insert is refused, with no row.
if run_one enquiry-dedupe-ownership-runtime TZSEM_DEDUPE_DISPOSABLE=true && grep -q '^PASS ' "$work/enquiry-dedupe-ownership-runtime.out"; then
  pass "disposable: lost intake lock refuses the insert"
else
  fail "disposable: enquiry dedupe lost lock"
fi

# 5. Two urgent enquiries at the same moment send one admin alert (#651). Opt in as an administrator would, with an
#    empty window, then check that exactly one worker reached the mail handoff.
prep=$(wp eval '
$c = (int) TZSEM_Scoped_Store::company_id();
require_once WP_PLUGIN_DIR . "/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rate-limit.php";
delete_option( "tz_sem_urgent_alert_last_" . $c );
delete_option( TZSEM_Rate_Limit::option_name( "urgent-enquiry-alert|" . $c ) );
update_option( TZSEM_Enquiry_Triage::ALERT_ADMIN_OPTION, wp_json_encode( array( "version" => 1, "enabled" => "1", "administrator_id" => 1, "confirmed_at" => time() - 5, "revision" => bin2hex( random_bytes( 16 ) ) ) ), false );
echo is_email( get_option( "admin_email" ) ) ? "PREP_OK" : "PREP_NO_ADMIN_EMAIL";
' --user=1 2>&1)
d="$work/urgent"; mkdir "$d"
if [ "$prep" = PREP_OK ]; then
  run_pair enquiry-urgent-alert-race-runtime urgent TZSEM_URGENT_ALERT_WORKER TZSEM_URGENT_ALERT_DISPOSABLE=true "TZSEM_URGENT_ALERT_FIXTURE_DIR=$d"
  mails=$(find "$d" -name 'mail-*' | wc -l)
  if [ "$(cat "$work/urgent-a.rc")" = 0 ] && [ "$(cat "$work/urgent-b.rc")" = 0 ] && [ "$mails" -eq 1 ]; then
    pass "disposable: two urgent enquiries at the same moment reach the mail handoff once"
  else
    fail "disposable: urgent alert race (mail attempts=$mails)"
  fi
else
  fail "disposable: urgent alert race setup ($prep)"
fi
wp eval 'delete_option( TZSEM_Enquiry_Triage::ALERT_ADMIN_OPTION );' --user=1 > /dev/null 2>&1 || true

# 6. The owner's plan check with a signed synthetic pairing (#584).
if run_one plan-check-owner-runtime TZSEM_PLAN_CHECK_DISPOSABLE=true && summary_clean plan-check-owner-runtime; then
  pass "disposable: owner plan check ran clean"
else
  fail "disposable: owner plan check"
fi

# 7. Historical waitlist outcomes stay visible without offering a waitlist (#645).
if run_one waitlist-history-display-runtime TZSEM_WAITLIST_HISTORY_DISPOSABLE=true && summary_clean waitlist-history-display-runtime; then
  pass "disposable: waitlist history display ran clean"
else
  fail "disposable: waitlist history display"
fi

echo "Summary (disposable-site-checks): $fails failed"
[ "$fails" -eq 0 ]
