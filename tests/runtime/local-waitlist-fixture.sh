#!/usr/bin/env bash
# Actual disposable WP/MariaDB, separate WP-CLI sessions for races. No provider effects.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"; WP_CLI="${WP_CLI:-wp}"
: "${WP_ROOT:?disposable WP_ROOT required}"
BASE_URL="${B:?disposable loopback URL required}"
[[ "$BASE_URL" =~ ^http://(127\.0\.0\.1|localhost):[0-9]+$ ]] || { echo "FAIL use loopback fixture URL only"; exit 1; }
DIR="$(mktemp -d)"; F=""; G=""; OPTIN=0
run(){ TZSEM_WL_MODE="$1" TZSEM_WL_FORM="${2:-0}" TZSEM_WL_ID="${3:-0}" TZSEM_WL_EMAIL="${4:-a@example.test}" TZSEM_WL_REV="${5:-}" TZSEM_WL_MARKER="$DIR/locked" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/local-waitlist-fixture.php" --user=1; }
cleanup(){ status=$?; if [ "$OPTIN" -eq 1 ]; then $WP_CLI --allow-root --path="$WP_ROOT" config delete TZSEM_LOCAL_WAITLIST_ENABLED --quiet >/dev/null 2>&1 || true; fi; if [ "$status" -ne 0 ]; then cat "$DIR"/first "$DIR"/second 2>/dev/null || true; fi; [ -z "$F" ] || run cleanup "$F" >/dev/null 2>&1 || true; [ -z "$G" ] || run cleanup "$G" >/dev/null 2>&1 || true; rm -rf "$DIR"; }
trap cleanup EXIT
# Refuse before any config write unless the exact loopback site and both
# reserved synthetic accounts from the runtime provisioning are present.
TZSEM_WL_BASE="$BASE_URL" $WP_CLI --allow-root --path="$WP_ROOT" eval '
    $a=get_user_by("login","rtadmin"); $b=get_user_by("login","rtsub");
    if (untrailingslashit(home_url())!==getenv("TZSEM_WL_BASE") ||
        !in_array(get_option("admin_email"),array("rt-admin@example.test","admin@example.test"),true) ||
        !$a || !$b || "rt-admin@example.test"!==$a->user_email || "rt-sub@example.test"!==$b->user_email) {
        WP_CLI::error("Not the disposable waitlist fixture site");
    }
' --user=1 >/dev/null
# This disposable site's config must not already contain a waitlist switch.
# No activation survives the fixture, even after a failed assertion.
if $WP_CLI --allow-root --path="$WP_ROOT" config has TZSEM_LOCAL_WAITLIST_ENABLED --quiet >/dev/null 2>&1; then
  echo 'FAIL unexpected preconfigured waitlist switch on disposable fixture'; exit 1
fi
run gate_disabled | grep -qx 'WL_GATE=disabled'
CODE="$(curl -s --noproxy '*' --max-time 20 -o /dev/null -w '%{http_code}' --data-urlencode action=tzsem_local_waitlist_customer "$BASE_URL/wp-admin/admin-post.php")"
test "$CODE" = 400
echo 'PASS default waitlist has no visitor route or owner offer/menu; direct actions refuse'
OPTIN=1
$WP_CLI --allow-root --path="$WP_ROOT" config set TZSEM_LOCAL_WAITLIST_ENABLED true --quiet
run gate_disabled | grep -qx 'WL_GATE=disabled'
echo 'PASS string true does not activate the strict boolean gate'
$WP_CLI --allow-root --path="$WP_ROOT" config set TZSEM_LOCAL_WAITLIST_ENABLED true --raw --quiet
run gate_enabled | grep -qx 'WL_GATE=enabled'
F="$(run setup | sed -n 's/^WL_FORM=//p')"
source_id(){ run source "$F" 0 "$1" | sed -n 's/^WL_ID=//p'; }
snap(){ run snapshot "$F" "$1" "$2"; }
rev(){ snap "$1" "$2" | sed -n 's/^WL_REV=//p'; }
res(){ run "$@" | grep -qx "WL_RESULT=$EXPECTED"; }
A="$(source_id a@example.test)"; B="$(source_id b@example.test)"; C="$(source_id c@example.test)"
EXPECTED=consent res join_no_consent "$F" "$A" a@example.test
EXPECTED=unavailable res join "$F" "$A" b@example.test
EXPECTED=waiting res join "$F" "$A" a@example.test
EXPECTED=waiting res join "$F" "$A" a@example.test
AR="$(rev "$A" a@example.test)"
EXPECTED=forbidden res forbidden_offer "$F" "$A" a@example.test "$AR"
EXPECTED=offered res offer "$F" "$A" a@example.test "$AR"
AR="$(rev "$A" a@example.test)"
EXPECTED=consent res accept_no_consent "$F" "$A" a@example.test "$AR"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=0:0:0'
echo 'PASS verified join consent, foreign customer refusal, owner-only offer and accept consent'
EXPECTED=waiting res join "$F" "$B" b@example.test
BR="$(rev "$B" b@example.test)"
EXPECTED=offered res offer "$F" "$B" b@example.test "$BR"
BR="$(rev "$B" b@example.test)"
EXPECTED=unknown res accept_close_fail "$F" "$A" a@example.test "$AR"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=0:0:0'
snap "$A" a@example.test | grep -qx 'WL_STATE=offered'
echo 'PASS uncertain waitlist rollback and failed close retain capacity until actual connection termination'
EXPECTED=unknown res normal_close_fail "$F" "$A" a@example.test "$AR"
echo 'PASS ordinary public capacity frame and nested failure keep mutex until actual DB termination'
EXPECTED=save res accept_fail "$F" "$A" a@example.test "$AR"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=0:0:0'
snap "$A" a@example.test | grep -qx 'WL_STATE=offered'
echo 'PASS fill receipt failure rolls back new row, confirmation and acceptance'
run accept_hold "$F" "$A" a@example.test "$AR" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep 0.05; done; test -f "$DIR/locked"
run accept "$F" "$B" b@example.test "$BR" > "$DIR/second"; wait "$PID"
grep -qx 'WL_RESULT=accepted' "$DIR/first"; grep -qx 'WL_RESULT=capacity' "$DIR/second"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=1:1:1'
snap "$B" b@example.test | grep -qx 'WL_COUNTS=0:0:0'
NEW="$(snap "$A" a@example.test | sed -n 's/^WL_NEW=//p')"
EXPECTED=accepted res accept "$F" "$A" a@example.test "$AR"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=1:1:1'
echo 'PASS concurrent different offers cannot oversell; replay retains one canonical booking and two distinct receipts'
EXPECTED=cancelled res cancel_new "$F" "$NEW" a@example.test
EXPECTED=accepted res accept "$F" "$B" b@example.test "$BR"
snap "$B" b@example.test | grep -qx 'WL_COUNTS=1:1:1'
EXPECTED=accepted res accept "$F" "$A" a@example.test "$AR"
snap "$A" a@example.test | grep -qx 'WL_COUNTS=1:1:1'
echo 'PASS cancelled slot releases capacity; original acceptance never creates another booking'
EXPECTED=waiting res join "$F" "$C" c@example.test
CR="$(rev "$C" c@example.test)"
# The accepted B now occupies 11:00; cancel B to exercise expiry and withdrawal on a free slot.
BNEW="$(snap "$B" b@example.test | sed -n 's/^WL_NEW=//p')"
EXPECTED=cancelled res cancel_new "$F" "$BNEW" b@example.test
EXPECTED=offered res offer "$F" "$C" c@example.test "$CR"
CR="$(rev "$C" c@example.test)"
run expire "$F" "$C" c@example.test
EXPECTED=expired res accept "$F" "$C" c@example.test "$CR"
EXPECTED=offered res offer "$F" "$C" c@example.test "$CR"
NEWREV="$(rev "$C" c@example.test)"
EXPECTED=stale res accept "$F" "$C" c@example.test "$CR"
EXPECTED=withdrawn res withdraw "$F" "$C" c@example.test "$NEWREV"
EXPECTED=stale res accept "$F" "$C" c@example.test "$NEWREV"
snap "$C" c@example.test | grep -qx 'WL_COUNTS=0:0:0'
D="$(source_id d@example.test)"
run forge "$F" "$D" d@example.test
EXPECTED=unavailable res join "$F" "$D" d@example.test
EXPECTED=unavailable res accept "$F" "$D" d@example.test aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
echo 'PASS expiry, stale revision, withdrawal and forged local metadata all refuse'
run export "$F" "$A" a@example.test | grep -qx 'WL_EXPORT=verified'
echo 'PASS privacy export includes waitlist consent and accepted reference, excludes internal signature'

run portal "$F" "$A" a@example.test | grep -qx 'WL_PORTAL=verified'
echo 'PASS accepted reference is rendered in actual authenticated customer portal'
E="$(source_id e@example.test)"
EXPECTED=waiting res join "$F" "$E" e@example.test
ER="$(rev "$E" e@example.test)"
EXPECTED=offered res offer "$F" "$E" e@example.test "$ER"
ER="$(rev "$E" e@example.test)"
rm -f "$DIR/locked"
run accept_hold "$F" "$E" e@example.test "$ER" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep 0.05; done; test -f "$DIR/locked"
run accept "$F" "$E" e@example.test "$ER" > "$DIR/second"; wait "$PID"
grep -qx 'WL_RESULT=accepted' "$DIR/first"; grep -qx 'WL_RESULT=accepted' "$DIR/second"
test "$(sed -n 's/^WL_RESULT_ID=//p' "$DIR/first")" = "$(sed -n 's/^WL_RESULT_ID=//p' "$DIR/second")"
snap "$E" e@example.test | grep -qx 'WL_COUNTS=1:1:1'
echo 'PASS concurrent same-offer replay returns one original booking identity'

G="$(run setup | sed -n 's/^WL_FORM=//p')"
R="$(run source "$G" 0 race@example.test | sed -n 's/^WL_ID=//p')"
EXPECTED=waiting res join "$G" "$R" race@example.test
RR="$(run snapshot "$G" "$R" race@example.test | sed -n 's/^WL_REV=//p')"
EXPECTED=offered res offer "$G" "$R" race@example.test "$RR"
RR="$(run snapshot "$G" "$R" race@example.test | sed -n 's/^WL_REV=//p')"
rm -f "$DIR/locked"
run accept_before_authority "$G" "$R" race@example.test "$RR" > "$DIR/first" & PID=$!
for i in $(seq 1 100); do [ ! -f "$DIR/locked" ] || break; sleep 0.05; done; test -f "$DIR/locked"
EXPECTED=blocked res block "$G" "$R" race@example.test
wait "$PID"
grep -qx 'WL_RESULT=save' "$DIR/first"
run snapshot "$G" "$R" race@example.test | grep -qx 'WL_COUNTS=0:0:0'
echo 'PASS direct admin blocked-time writer wins between checks; canonical acceptance rechecks after routing mutex and refuses'
if [ -n "$BASE_URL" ]; then
  H="$(source_id http@example.test)"
  # Synthetic session data stays in shell variables, not the CI log.
  PROOF="$(run http_proof "$F" "$H" http@example.test)"
  COOKIE="$(printf '%s\n' "$PROOF" | sed -n 's/^WL_COOKIE=//p')"
  NONCE="$(printf '%s\n' "$PROOF" | sed -n 's/^WL_NONCE=//p')"
  HMAC="$(printf '%s\n' "$PROOF" | sed -n 's/^WL_PROOF=//p')"
  [ -n "$COOKIE" ] && [ -n "$NONCE" ] && [ -n "$HMAC" ]
  COMMON=(--data-urlencode action=tzsem_local_waitlist_customer --data-urlencode cmd=join --data-urlencode "booking_id=$H" --data-urlencode rev= --data-urlencode consent=1 --data-urlencode "_wpnonce=$NONCE")
  CODE="$(curl -s --noproxy '*' --max-time 20 -o /dev/null -w '%{http_code}' --cookie "tz_sem_portal_session=$COOKIE" "${COMMON[@]}" --data-urlencode proof=forged "$BASE_URL/wp-admin/admin-post.php")"
  test "$CODE" = 403
  snap "$H" http@example.test | grep -qx 'WL_STATE=none'
  CODE="$(curl -s --noproxy '*' --max-time 20 -o /dev/null -w '%{http_code}' "${COMMON[@]}" --data-urlencode "proof=$HMAC" "$BASE_URL/wp-admin/admin-post.php")"
  test "$CODE" = 403
  CODE="$(curl -s --noproxy '*' --max-time 20 -o /dev/null -w '%{http_code}' --cookie "tz_sem_portal_session=$COOKIE" "${COMMON[@]}" --data-urlencode "proof=$HMAC" "$BASE_URL/wp-admin/admin-post.php")"
  test "$CODE" = 302
  snap "$H" http@example.test | grep -qx 'WL_STATE=waiting'
  echo 'PASS mounted HTTP customer join refuses missing session or forged proof and accepts exact session-bound POST'
else
  echo 'FAIL mounted HTTP waitlist test requires B (disposable local base URL)'
  exit 1
fi

# Return to the actual release default. Existing lawful records remain within
# the ordinary privacy export/erase path; no visitor/owner offering survives.
$WP_CLI --allow-root --path="$WP_ROOT" config delete TZSEM_LOCAL_WAITLIST_ENABLED --quiet
OPTIN=0
run gate_disabled | grep -qx 'WL_GATE=disabled'
run export "$F" "$A" a@example.test | grep -qx 'WL_EXPORT=verified'
run erase_off "$F" "$E" e@example.test | grep -qx 'WL_ERASE_OFF=verified'
snap "$A" a@example.test | grep -qx 'WL_COUNTS=1:1:1'
echo 'PASS disabled waitlist retains ordinary privacy export and erases existing accepted records without touching another customer'
