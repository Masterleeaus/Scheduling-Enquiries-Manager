#!/usr/bin/env bash
# Installed, loopback-only portal privacy response checks. Synthetic identities, no email or vendor calls.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
BASE="${B:?loopback WordPress URL required}"
[[ "$BASE" =~ ^http://(127\.0\.0\.1|localhost)(:[0-9]+)?/?$ ]] || { echo "FAIL portal-cache requires disposable loopback site"; exit 1; }
WP_ROOT="${WP_ROOT:?}"
WP_CLI="${WP_CLI:-wp}"
T="$(mktemp -d)"
legacy_mu=""
export TZSEM_PORTAL_CACHE_NEW_SESSION=""
export TZSEM_PORTAL_CACHE_FIXTURE="$(od -An -tx1 -N10 /dev/urandom | tr -d ' \n')"
cleanup() {
    TZSEM_PORTAL_CACHE_MODE=cleanup $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/portal-cache-state.php" --user=1 >/dev/null 2>&1 || true
    if [ -n "$legacy_mu" ]; then rm -f "$legacy_mu"; fi
    rm -rf "$T"
}
trap cleanup EXIT
TZSEM_PORTAL_CACHE_MODE=setup $WP_CLI --allow-root --path="$WP_ROOT" eval-file "$HERE/portal-cache-state.php" --user=1 > "$T/state"
# Only parse known keys/strict fixture values, never source arbitrary WordPress stdout.
v() { sed -n "s/^$1=//p" "$T/state" | tail -1; }
portal="$(v PORTAL)"; embedded="$(v EMBEDDED)"; public="$(v PUBLIC)"
a="$(v A)"; b="$(v B)"; x="$(v X)"; link="$(v LOGIN)"
mail_a="$(v MAIL_A)"; mail_b="$(v MAIL_B)"
for id in "$portal" "$embedded" "$public"; do [[ "$id" =~ ^[0-9]+$ ]] || { echo 'FAIL missing fixture page'; exit 1; }; done
for token in "$a" "$b" "$x" "$link"; do [[ "$token" =~ ^[A-Za-z0-9]{40}$ ]] || { echo 'FAIL missing fixture token'; exit 1; }; done
pass=0; fail=0
check() { if "$@"; then echo "PASS portal-cache: $label"; pass=$((pass+1)); else echo "FAIL portal-cache: $label"; fail=$((fail+1)); fi; }
fetch() {
    local name="$1" page="$2" cookie="$3" query="${4:-}"
    curl -fsS -D "$T/$name.h" -o "$T/$name.b" -H "Cookie: $cookie" "${BASE%/}/?page_id=$page$query"
}
private() {
    grep -qi '^Cache-Control:.*no-store' "$T/$1.h" &&
    grep -qi '^Cache-Control:.*private' "$T/$1.h" &&
    grep -qi '^Referrer-Policy: no-referrer' "$T/$1.h" &&
    ! grep -qi '^ETag:' "$T/$1.h" &&
    ! grep -qi '^Last-Modified:' "$T/$1.h"
}
absent() { ! grep -Fq "$2" "$T/$1.b"; }
fetch signed "$portal" "tz_sem_portal_session=$a"
fetch other "$portal" "tz_sem_portal_session=$b"
fetch foreign "$portal" "tz_sem_portal_session=$x"
fetch guest "$portal" ''
fetch embedded "$embedded" "tz_sem_portal_session=$a"
fetch public "$public" ''
fetch cookie_public "$public" "tz_sem_portal_session=$a"
fetch link "$portal" '' "&tz_sem_portal_login=$link"
# A bearer in a noncanonical or unexpected URL is still sensitive before any redirect or validation.
fetch offpage_link "$public" '' "&tz_sem_portal_login=$link"
curl -fsS -D "$T/home_link.h" -o "$T/home_link.b" "${BASE%/}/?tz_sem_portal_login=$link"
curl -fsS -D "$T/offpage_post.h" -o "$T/offpage_post.b" \
    --data-urlencode "tz_sem_portal_login=$link" --data-urlencode "_wpnonce=invalid" "${BASE%/}/?page_id=$public"
# WordPress 6.6's anonymous wp_get_nocache_headers() supplies only
# no-cache/must-revalidate/max-age=0. Its wp_die() invokes nocache_headers()
# after the initial protection. Reproduce that default even on newer cores
# using a temporary, test-only MU shim gated by a synthetic request header.
mkdir -p "$WP_ROOT/wp-content/mu-plugins"
legacy_mu="$(mktemp "$WP_ROOT/wp-content/mu-plugins/tzsem-portal-cache-legacy-XXXXXX.php")"
cat > "$legacy_mu" <<'PHP'
<?php
add_filter( 'nocache_headers', static function ( $headers ) {
    if ( isset( $_SERVER['HTTP_X_TZSEM_PORTAL_CACHE_LEGACY_FIXTURE'] ) && '1' === $_SERVER['HTTP_X_TZSEM_PORTAL_CACHE_LEGACY_FIXTURE'] && ! is_user_logged_in() ) {
        $headers['Cache-Control'] = 'no-cache, must-revalidate, max-age=0';
    }
    return $headers;
}, PHP_INT_MIN );
PHP
curl -fsS -D "$T/legacy_link.h" -o "$T/legacy_link.b" -H 'X-TZSEM-Portal-Cache-Legacy-Fixture: 1' "${BASE%/}/?page_id=$portal&tz_sem_portal_login=$link"
curl -fsS -D "$T/legacy_offpage.h" -o "$T/legacy_offpage.b" -H 'X-TZSEM-Portal-Cache-Legacy-Fixture: 1' "${BASE%/}/?page_id=$public&tz_sem_portal_login=$link"
curl -fsS -D "$T/legacy_home.h" -o "$T/legacy_home.b" -H 'X-TZSEM-Portal-Cache-Legacy-Fixture: 1' "${BASE%/}/?tz_sem_portal_login=$link"
rm -f "$legacy_mu"; legacy_mu=""


for response in signed other foreign guest embedded cookie_public link offpage_link home_link offpage_post legacy_link legacy_offpage legacy_home; do
    label="$response is private, no-store and no-referrer without validators"; check private "$response"
done
label="ordinary anonymous public response is not unnecessarily marked private"; check bash -c '! grep -qi "^Cache-Control:.*no-store" "$1" && ! grep -qi "^Referrer-Policy: no-referrer" "$1"' _ "$T/public.h"
label="guest A response contains only own identity"; check grep -Fq "Signed in as <strong>$mail_a" "$T/signed.b"
label="guest A never sees B identity"; check absent signed "$mail_b"
label="guest B response contains only own identity"; check grep -Fq "Signed in as <strong>$mail_b" "$T/other.b"
label="guest B never sees A identity"; check absent other "$mail_a"
label="foreign tenant session never sees B identity"; check absent foreign "$mail_b"
label="anonymous visitor is offered sign-in rather than data"; check grep -Fq 'Send sign-in link' "$T/guest.b"
label="embedded shortcode holds the same signed session"; check grep -Fq "Signed in as <strong>$mail_a" "$T/embedded.b"
label="one-time GET shows explicit confirmation without signing in"; check grep -Fq 'Confirm to open your bookings' "$T/link.b"
label="guest A sees only its booking marker"; check grep -Fq "Portal unique visit A $TZSEM_PORTAL_CACHE_FIXTURE" "$T/signed.b"
label="guest A never sees B booking marker"; check absent signed "Portal unique visit B $TZSEM_PORTAL_CACHE_FIXTURE"
label="guest B sees only its booking marker"; check grep -Fq "Portal unique visit B $TZSEM_PORTAL_CACHE_FIXTURE" "$T/other.b"
label="guest B never sees A booking marker"; check absent other "Portal unique visit A $TZSEM_PORTAL_CACHE_FIXTURE"
# Confirm real one-time link via POST. Never send its credential to any other origin and don't follow redirects.
nonce="$(sed -n 's/.*name="_wpnonce" value="\([A-Za-z0-9]*\)".*/\1/p' "$T/link.b" | head -1)"
[[ "$nonce" =~ ^[A-Za-z0-9]+$ ]] || { echo 'FAIL portal-cache missing confirm nonce'; exit 1; }
curl -fsS -D "$T/confirmed.h" -o "$T/confirmed.b" -c "$T/jar" \
  --data-urlencode "tz_sem_portal_login=$link" --data-urlencode "_wpnonce=$nonce" "${BASE%/}/?page_id=$portal"
label="confirmed sign-in response is private, no-store and no-referrer"; check private confirmed
location="$(sed -n 's/^[Ll]ocation: *//p' "$T/confirmed.h" | tr -d '\r')"
label="confirmed redirect stays on portal without credential in URL"; check test "$location" = "${BASE%/}/?page_id=$portal"
label="session cookie is HttpOnly and SameSite=Lax"; check bash -c 'grep -qi "^Set-Cookie: tz_sem_portal_session=.*httponly" "$1" && grep -qi "^Set-Cookie: tz_sem_portal_session=.*samesite=lax" "$1"' _ "$T/confirmed.h"
export TZSEM_PORTAL_CACHE_NEW_SESSION="$(awk '$6=="tz_sem_portal_session" {print $7}' "$T/jar" | tail -1)"
[[ "$TZSEM_PORTAL_CACHE_NEW_SESSION" =~ ^[A-Za-z0-9]{40}$ ]] || { echo 'FAIL portal-cache missing signed session'; exit 1; }
fetch confirmed_view "$portal" "tz_sem_portal_session=$TZSEM_PORTAL_CACHE_NEW_SESSION"
label="confirmed session returns own private dashboard"; check grep -Fq "Signed in as <strong>$mail_a" "$T/confirmed_view.b"
label="confirmed session dashboard has no-store and no-referrer"; check private confirmed_view

label="early portal cookie hook opts out cooperating page caches"; check test "$(v CACHE_FLAG)" = 1
echo "Summary (portal-cache-http): $pass passed, $fail failed"
[ "$fail" -eq 0 ]
