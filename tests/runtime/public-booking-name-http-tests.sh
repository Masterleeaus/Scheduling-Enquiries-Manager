#!/usr/bin/env bash
# Public booking with a name and an email only (no phone), POSTed over HTTP to the public form handler (issue #420).
#   1. the public form page renders with its nonce and sequence
#   2. the POST carries name and email, and no phone field, and the handler accepts the request (HTTP 2xx or 3xx)
#   3. exactly one stored booking carries the test email
#   4. that booking keeps the name, and the phone is empty (the phone field is optional)
#   5. the bookings list reads the name as the customer
# The CAPTCHA is not bypassed or turned off. When calendar 1 requires it, the script answers it the way a visitor does:
# it loads the security code image with the visitor's cookie jar and reads the code the server stored for that image.
# No live provider is called. Env: B (base URL), WP_ROOT (site folder), WP_CLI (command).
# Exit 0: every check passed; 1: a check failed; 2: setup could not run.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
B="${B:-${TZSEM_RT_URL:-}}"
WP_CLI="${WP_CLI:-wp}"
[ -n "$B" ] && [ -n "${WP_ROOT:-}" ] || { echo "FAIL public-booking-name-http -- set B and WP_ROOT"; exit 2; }
pass=0; fail=0; gap=0
ok()   { echo "PASS $1 -- $2"; pass=$((pass+1)); }
bad()  { echo "FAIL $1 -- $2"; fail=$((fail+1)); }
gapl() { echo "GAP $1 -- $2"; gap=$((gap+1)); }

tag="$(date +%s%N | tail -c 9)"
EMAIL="pn-$tag@example.test"
NAME="Name Only $tag"
JAR="$(mktemp)"
BODY="$(mktemp)"
# Helper call: wpe <mode>. The state helper prints KEY=value lines for this script to read.
wpe() { env TZSEM_PN_MODE="$1" TZSEM_PN_EMAIL="$EMAIL" TZSEM_PN_CHALLENGE="${CHALLENGE:-}" $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/public-booking-name-state.php" --user=1 2>&1; }
# Whatever happens, the test rows, the calendar row and the page are put back.
CONNECTED="${TZSEM_PN_CONNECTED:-0}"
MU_FIXTURE=""
RECOVERY_TOKEN="$(php -r 'echo bin2hex(random_bytes(32));')"
RECOVERY_ARGS=()
if [ "$CONNECTED" = 1 ]; then RECOVERY_ARGS=(--data-urlencode "tzsem_recovery_token=$RECOVERY_TOKEN"); fi
cleanup() {
  rm -f "$JAR" "$BODY"
  wpe restore >/dev/null 2>&1
  if [ -n "$MU_FIXTURE" ]; then rm -f "$MU_FIXTURE"; fi
}
trap cleanup EXIT

SETUP="$(wpe setup)"
CAPTCHA="$(echo "$SETUP" | sed -n 's/^TZSEM_PN_CAPTCHA=//p')"
if [ "$CAPTCHA" != "on" ] && [ "$CAPTCHA" != "off" ]; then echo "FAIL public-booking setup -- $SETUP"; exit 2; fi
PAGE_ID="$(echo "$SETUP" | sed -n 's/^TZSEM_PN_PAGE=//p')"
DATE="$(echo "$SETUP" | sed -n 's/^TZSEM_PN_DATE=//p')"
if [ -z "$PAGE_ID" ] || [ -z "$DATE" ]; then echo "FAIL public-booking setup -- $SETUP"; exit 2; fi

if [ "$CONNECTED" = "1" ]; then
  mkdir -p "$WP_ROOT/wp-content/mu-plugins" || exit 2
  fixture="$WP_ROOT/wp-content/mu-plugins/tzsem-connected-booking-ci.php"
  if [ -e "$fixture" ]; then echo "FAIL connected fixture path already exists"; exit 2; fi
  cp "$HERE/connected-booking-http-fixture.php" "$fixture" || exit 2
  MU_FIXTURE="$fixture"
  SETUP_CONNECTED="$(wpe connected_setup)"
  if ! grep -q '^TZSEM_CB_READY=1$' <<< "$SETUP_CONNECTED"; then echo "FAIL connected setup -- $SETUP_CONNECTED"; exit 2; fi
fi

submit_public() {
  : > "$JAR"
# 1. The form renders with its nonce and sequence. WordPress may redirect ?page_id=N to the permalink; post to the final URL.
PAGE="$B/?page_id=$PAGE_ID"
PAGE="$(curl -s -L -o /dev/null -w '%{url_effective}' --max-time 30 "$PAGE" || true)"
html="$(curl -s -L --max-time 30 -c "$JAR" -b "$JAR" "$PAGE" || true)"
nonce="$(printf '%s' "$html" | grep -o '<input name="anonce"[^>]*>' | grep -o 'value="[^"]*"' | head -1 | cut -d'"' -f2)"
# Attribute order is not fixed: wp_kses sorts attributes (name, type, value), so read the value from the whole tag.
seq="$(printf '%s' "$html" | grep -o '<input[^>]*name="tz_sem_pform_psequence"[^>]*>' | head -1 | grep -o 'value="[^"]*"' | head -1 | cut -d'"' -f2)"
if [ -n "$nonce" ] && [ -n "$seq" ]; then
  ok "public form renders with its nonce" "sequence=$seq"
else
  bad "public form renders with its nonce" "nonce or sequence missing (page redirect target: $PAGE, length ${#html})"
  echo "Summary (public-booking-name-http): $pass passed, $fail failed, $gap gap"
  exit 1
fi

# The security code, when the calendar asks for one: load the image as the visitor, then read the stored code.
answer=""
if [ "$CAPTCHA" = "on" ]; then
  captcha_src="$(printf '%s' "$html" | grep -o 'src="[^"]*tz_sem_scheduling_captcha=captcha[^"]*"' | head -1 | sed 's/^src="//; s/"$//; s/&#0*38;/\&/g; s/&amp;/\&/g')"
  if [ -n "$captcha_src" ]; then
    curl -s --max-time 30 -c "$JAR" -b "$JAR" -o /dev/null "$captcha_src" || true
    CHALLENGE="$(awk '$6 ~ /^rand_code/ {print $7}' "$JAR" | tail -1)"
    [ -n "$CHALLENGE" ] && answer="$(wpe answer | sed -n 's/^TZSEM_PN_CODE=//p')"
  fi
  if [ -n "$answer" ]; then
    ok "security code is answered as a visitor would" "code read for the image this visitor loaded"
  else
    bad "security code is answered as a visitor would" "no image or no stored code (image: ${captcha_src:-missing})"
  fi
fi

# 2. POST with the name and the email only. There is no phone field in the request at all.
code="$(curl -s --max-time 60 -o "$BODY" -w '%{http_code}' -b "$JAR" -c "$JAR" -X POST "$PAGE" \
  --data-urlencode "tz_sem_scheduling_pform_process=1" \
  --data-urlencode "tz_sem_scheduling_id=1" \
  --data-urlencode "tz_sem_pform_psequence=$seq" \
  --data-urlencode "anonce=$nonce" \
  --data-urlencode "hdcaptcha_tz_sem_scheduling_post=$answer" \
  --data-urlencode "fieldname1$seq=$DATE 13:00/14:00 0 1" \
  --data-urlencode "name$seq=$NAME" \
  --data-urlencode "email$seq=$EMAIL" "${RECOVERY_ARGS[@]}" || true)"
if [[ "$code" =~ ^[23][0-9][0-9]$ ]]; then
  ok "public POST with name and email only reaches the handler" "HTTP $code"
else
  bad "public POST with name and email only reaches the handler" "HTTP ${code:-000}: $(tr '\n' ' ' < "$BODY" | head -c 160)"
fi

}
submit_public

if [ "$CONNECTED" = "1" ]; then
  check_state() {
    local expected="$1" state lookup
    state="$(wpe connected_status)"
    lookup="$(wpe lookup)"
    if grep -qx "TZSEM_CB_CALLS=$expected" <<< "$state" &&
       grep -qx "TZSEM_CB_VALID=$expected" <<< "$state" &&
       grep -qx 'TZSEM_CB_KEYS=1' <<< "$state" &&
       grep -qx "TZSEM_CB_NONCES=$expected" <<< "$state" &&
       grep -qx 'TZSEM_CB_RECEIPTS=1' <<< "$state" &&
       grep -qx 'TZSEM_PN_ROWS=0' <<< "$lookup"; then
      ok "connected state $expected" "one receipt, one key, fresh nonces, zero local bookings"
    else
      bad "connected state $expected" "$state / $lookup"
    fi
  }
  if grep -q 'The connected booking could not be confirmed' "$BODY" && ! grep -q 'Your booking is confirmed' "$BODY"; then
    ok "connected timeout refuses local fallback" "no false confirmation"
  else
    bad "connected timeout refuses local fallback" "unexpected response: $(tr '\n' ' ' < "$BODY" | head -c 200)"
  fi
  check_state 1
  GUARD="$(wpe connected_guard)"
  if grep -qx 'TZSEM_CB_GUARD=1' <<< "$GUARD"; then
    ok "connected calendar refuses local single and mixed series writes" "no row or capacity callback"
  else
    bad "connected calendar refuses local single and mixed series writes" "$GUARD"
  fi
  recover_public() {
    local recovery_html recovery_markup recovery_nonce recovery_url
    recovery_html="$(curl -s -L --max-time 30 -c "$JAR" -b "$JAR" "$PAGE")"
    recovery_markup="$(printf '%s' "$recovery_html" | grep -o '<div[^>]*data-tzsem-recovery[^>]*>' | head -1)"
    recovery_nonce="$(printf '%s' "$recovery_markup" | grep -o 'data-nonce="[^"]*"' | head -1 | cut -d'"' -f2)"
    recovery_url="$(printf '%s' "$recovery_markup" | grep -o 'data-url="[^"]*admin-ajax.php"' | head -1 | cut -d'"' -f2)"
    if [ -z "$recovery_nonce" ] || [ -z "$recovery_url" ]; then bad 'connected recovery control' 'missing reload markup'; return; fi
    curl -s --max-time 60 -o "$BODY" -b "$JAR" -c "$JAR" -X POST "$recovery_url" --data-urlencode 'action=tzsem_booking_recover' --data-urlencode "nonce=$recovery_nonce" --data-urlencode 'form=1' --data-urlencode "token=$RECOVERY_TOKEN"
  }
  wpe connected_retry >/dev/null || exit 2
  recover_public
  if grep -q '"status":"confirmed"' "$BODY" && grep -q 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' "$BODY"; then
    ok "connected retry confirms original signed receipt" "same canonical reference"
  else
    bad "connected retry confirms original signed receipt" "unexpected response: $(tr '\n' ' ' < "$BODY" | head -c 200)"
  fi
  check_state 2
  wpe connected_rotate >/dev/null || exit 2
  recover_public
  if grep -q '"status":"confirmed"' "$BODY" && grep -q 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' "$BODY"; then
    ok "connected rotation retains request identity" "same canonical reference with new credential"
  else
    bad "connected rotation retains request identity" "unexpected response"
  fi
  check_state 3
  wpe connected_revoke >/dev/null || exit 2
  recover_public
  if grep -q '"status":"unconfirmed"' "$BODY"; then
    ok "connected revocation prevents transport and local fallback" "no confirmation"
  else
    bad "connected revocation prevents transport and local fallback" "unexpected response"
  fi
  check_state 3
  echo "Summary (connected-booking-http): $pass passed, $fail failed, $gap gap"
  [ "$fail" -eq 0 ]
  exit $?
fi

# 3. Exactly one stored booking carries the test email.
LOOK="$(wpe lookup)"
rows="$(echo "$LOOK" | sed -n 's/^TZSEM_PN_ROWS=//p')"
if [ "$rows" = "1" ]; then
  ok "one booking is stored for the test email" "rows=1"
else
  bad "one booking is stored for the test email" "rows=${rows:-?} (handler message: $(tr '\n' ' ' < "$BODY" | head -c 160))"
fi

# 4. The stored booking keeps the name, and no phone was stored.
stored_name="$(echo "$LOOK" | sed -n 's/^TZSEM_PN_NAME=//p')"
stored_phone="$(echo "$LOOK" | sed -n 's/^TZSEM_PN_PHONE=//p')"
if [ "$stored_name" = "$NAME" ]; then
  ok "stored booking keeps the name from the POST" "name=$stored_name"
else
  bad "stored booking keeps the name from the POST" "expected '$NAME', stored '${stored_name:-empty}'"
fi
if [ -z "$stored_phone" ]; then
  ok "phone is optional: no phone is stored" "phone empty"
else
  bad "phone is optional: no phone is stored" "stored phone '$stored_phone' from a POST that sent none"
fi

# 5. The bookings list reads the name as the customer.
list_customer="$(echo "$LOOK" | sed -n 's/^TZSEM_PN_LIST_CUSTOMER=//p')"
if [ "$list_customer" = "$NAME" ]; then
  ok "bookings list shows the name as the customer" "customer=$list_customer"
else
  bad "bookings list shows the name as the customer" "expected '$NAME', list reads '${list_customer:-empty}'"
fi

echo "Summary (public-booking-name-http): $pass passed, $fail failed, $gap gap"
[ "$fail" -eq 0 ]
