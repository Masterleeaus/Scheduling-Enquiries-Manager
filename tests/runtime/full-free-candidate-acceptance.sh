#!/usr/bin/env bash
# Opt-in, private disposable installed-ZIP acceptance. Never run against a live WP site.
set -Eeuo pipefail
trap 'rc=$?; printf "FAIL full Free acceptance line %s (exit %s)\n" "$LINENO" "$rc" >&2; exit "$rc"' ERR
umask 077
: "${TZSEM_FULL_FREE_ACCEPTANCE:?}" "${TZSEM_FULL_MYSQL_DEFAULTS:?}" "${TZSEM_FULL_SOURCE_SHA:?}" "${TZSEM_FULL_STAGE_ROOT:?}" "${TZSEM_OUTER_UTS:?}" "${TZSEM_OUTER_NET:?}" "${CANDIDATE_ZIP:?}" "${CANDIDATE_ZIP_SHA:?}" "${CANDIDATE_STAGE:?}" "${WP_ROOT:?}" "${WP_CLI:?}"
[[ "$TZSEM_FULL_FREE_ACCEPTANCE" = 1 && "$TZSEM_FULL_SOURCE_SHA" =~ ^[a-f0-9]{40}$ && "$CANDIDATE_STAGE" =~ ^(fresh|upgraded)$ && "$CANDIDATE_ZIP_SHA" =~ ^[a-f0-9]{64}$ ]]
[[ "$(readlink /proc/self/ns/uts)" != "$TZSEM_OUTER_UTS" && "$(readlink /proc/self/ns/net)" != "$TZSEM_OUTER_NET" ]]
[[ "$(hostname)" = tzsem-fixture.test ]]
# The private runner creates only a same-namespace veth sink pair; all
# non-loopback IP output is denied and counted for both protocol families.
ip -j -d link show | python3 -c 'import json,sys; d={x["ifname"]:x for x in json.load(sys.stdin)}; pair=(("tzsink","tzpeer"),("tzpeer","tzsink")); ok=set(d)=={"lo","tzsink","tzpeer"} and all(d[n].get("linkinfo",{}).get("info_kind")=="veth" and "link_netnsid" not in d[n] and ("link" in d[n] or "link_index" in d[n]) and d[n].get("link",p)==p and d[n].get("link_index",d[p]["ifindex"])==d[p]["ifindex"] for n,p in pair); sys.exit(0 if ok else 1)'
for firewall in iptables ip6tables; do
  "$firewall" -C OUTPUT ! -o lo -j TZSEM_SCOPE
  "$firewall" -C TZSEM_SCOPE -j REJECT
done
[[ "$(realpath -e "$WP_ROOT")" = "$TZSEM_FULL_STAGE_ROOT" && ! -L "$WP_ROOT" ]]
if [[ "$CANDIDATE_STAGE" = fresh ]]; then [[ "$WP_ROOT" = */private-zip/wordpress ]]; else [[ "$WP_ROOT" =~ ^/tmp/tzsem-upg\.[[:alnum:]]+/wp$ ]]; fi
[[ "$(sha256sum "$CANDIDATE_ZIP" | cut -d' ' -f1)" = "$CANDIDATE_ZIP_SHA" ]]
[[ -f "$TZSEM_FULL_MYSQL_DEFAULTS" && ! -L "$TZSEM_FULL_MYSQL_DEFAULTS" && "$(stat -c %a "$TZSEM_FULL_MYSQL_DEFAULTS")" = 600 && "$(stat -c %u "$TZSEM_FULL_MYSQL_DEFAULTS")" = "$(id -u)" ]]
here="$(cd "$(dirname "$0")" && pwd)"
[[ "$(git -C "$here" rev-parse HEAD)" = "$TZSEM_FULL_SOURCE_SHA" ]]
socket='/tmp/tzsem-sentinel-mariadb/mysqld.sock'
[[ -S "$socket" && "$(realpath -e "$socket")" = "$socket" ]]
grep -Fqx "socket=$socket" "$TZSEM_FULL_MYSQL_DEFAULTS"
grep -Fqx 'protocol=socket' "$TZSEM_FULL_MYSQL_DEFAULTS"
wp_cases=('quote-request-share-wp-tests.php:quote-request-share-wp' 'booking-uploads-wp-tests.php:booking-uploads-wp' 'portal-csrf-wp-tests.php:portal-csrf-wp' 'portal-identity-erasure-wp-tests.php:portal-identity-erasure-wp' 'portal-session-switch-tests.php:portal-session-switch-tests' 'local-privacy-wp-tests.php:local-privacy-wp' 'booking-report-runtime-tests.php:booking-report-runtime' 'report-outcomes-runtime-tests.php:report-outcomes-runtime' 'faq-answers-admin-wp-tests.php:faq-answers-admin-wp' 'customer-save-navigation-wp-tests.php:customer-save-navigation-wp' 'cancel-assistant-oracle-wp-tests.php:cancel-assistant-oracle-wp' 'legacy-gateway-containment-wp-tests.php:legacy-gateway-containment-wp')
http_cases=('booking-uploads-http-tests.sh:booking-uploads-http' 'portal-cache-http-tests.sh:portal-cache-http')
for item in "${wp_cases[@]}" "${http_cases[@]}" booking-uploads-http-fixture.php free-local-ops-egress-check.php full-free-report-csv-browser.cjs answer-box-handoff-browser.cjs answer-box-handoff-browser-fixture.php setup-optin-browser.cjs smart-setup-browser.cjs screen-check.cjs debug-log-report.php; do
  [[ -f "$here/${item%%:*}" ]] || { echo "FAIL [$CANDIDATE_STAGE] required suite missing: ${item%%:*}"; exit 1; }
done
tmp=$(mktemp -d /tmp/tzsem-full.XXXXXX); clone="$tmp/wp"; mkdir "$clone"; id=$(openssl rand -hex 6)
db="tzsem_full_${CANDIDATE_STAGE}_${id}"; dbuser="tzfull_${id}"; dbpass=$(openssl rand -hex 16); created=0; user_created=0; server=''; dumped=0; slug=titan-zero-scheduling-enquiries-manager
sql(){ mysql --defaults-file="$TZSEM_FULL_MYSQL_DEFAULTS" --protocol=socket --socket="$socket" "$@"; }
orig(){ "$WP_CLI" --allow-root --path="$WP_ROOT" "$@"; }
wpc(){ "$WP_CLI" --allow-root --path="$clone" "$@"; }
wpcref(){ wpc --skip-plugins --skip-themes "$@"; }
dump_args=(--add-drop-table --skip-comments --skip-dump-date --order-by-primary --single-transaction --skip-lock-tables)
finish(){
  rc=$?; trap - EXIT
  if [[ "$rc" != 0 && -n "${egress_log:-}" && -f "$egress_log" ]] && declare -F report_egress >/dev/null; then report_egress failure || true; fi
  if [[ -n "$server" ]]; then pkill -P "$server" 2>/dev/null || true; kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; fi
  if [[ "$created" = 1 ]]; then sql -e "DROP DATABASE IF EXISTS \`$db\`;" || rc=1; fi
  if [[ "$user_created" = 1 ]]; then sql -e "DROP USER IF EXISTS '$dbuser'@'localhost';" || rc=1; fi
  if [[ "$dumped" = 1 ]]; then
    orig db export "$tmp/source-after.sql" "${dump_args[@]}" >/dev/null 2>&1 && cmp -s "$tmp/source.sql" "$tmp/source-after.sql" || { echo 'FAIL original stage DB changed during clone acceptance'; rc=1; }
    if [[ "$rc" = 0 ]]; then printf 'source database snapshot SHA256 %s\n' "$(sha256sum "$tmp/source.sql" | cut -d' ' -f1)"; fi
  fi
  if [[ "$rc" = 0 ]]; then echo "PASS [$CANDIDATE_STAGE] full required installed ZIP suite and original stage DB unchanged: $CANDIDATE_ZIP_SHA"; fi
  rm -rf -- "$tmp"; exit "$rc"
}
trap finish EXIT
orig_db=$(orig config get DB_NAME); [[ "$orig_db" =~ ^tzsem_(sentinel|rt_[0-9]+)$ ]] || { echo 'FAIL unexpected source DB'; exit 1; }
[[ "$(orig config get DB_HOST)" = "localhost:$socket" ]]
orig_user=$(orig config get DB_USER)
if [[ "$CANDIDATE_STAGE" = fresh ]]; then [[ "$orig_db" = tzsem_sentinel && "$orig_user" = fixture ]]; else [[ "$orig_db" =~ ^tzsem_rt_[0-9]+$ && "$orig_user" = "$orig_db" ]]; fi
for custom_path in WP_CONTENT_DIR WP_PLUGIN_DIR WPMU_PLUGIN_DIR UPLOADS; do
  if orig config has "$custom_path" >/dev/null 2>&1; then echo 'FAIL unexpected fixture content path override'; exit 1; fi
done
if [[ "$CANDIDATE_STAGE" = upgraded ]]; then
  [[ -L "$WP_ROOT/wp-content/plugins/$slug" && "$(realpath -e "$WP_ROOT/wp-content/plugins/$slug")" = "${WP_ROOT%/wp}/candidate/$slug" ]]
fi
# The upgraded fixture uses exactly one known plugin-directory symlink. No
# other source path may be linked outside the clone, including wp-config.php.
find -P "$WP_ROOT" -type l -print0 > "$tmp/symlinks"
while IFS= read -r -d '' link; do
  [[ "$CANDIDATE_STAGE" = upgraded && "$link" = "$WP_ROOT/wp-content/plugins/$slug" ]] || { echo 'FAIL unexpected fixture symlink'; exit 1; }
done < "$tmp/symlinks"
orig db export "$tmp/source.sql" "${dump_args[@]}" >/dev/null; dumped=1
# Reject archive path traversal or symbolic links before any copy/extract.
python3 - "$CANDIDATE_ZIP" "$slug" <<'PY'
import pathlib, stat, sys, zipfile
with zipfile.ZipFile(sys.argv[1]) as z:
    names = set()
    for entry in z.infolist():
        p = pathlib.PurePosixPath(entry.filename)
        if (p.is_absolute() or not p.parts or p.parts[0] != sys.argv[2] or '..' in p.parts
                or chr(92) in entry.filename or stat.S_ISLNK(entry.external_attr >> 16) or p in names):
            raise SystemExit('invalid candidate archive entry')
        names.add(p)
PY
mkdir "$tmp/archive"; unzip -q "$CANDIDATE_ZIP" -d "$tmp/archive"
diff -r "$tmp/archive/$slug" "$WP_ROOT/wp-content/plugins/$slug"
cp -a "$WP_ROOT/." "$clone/"; rm -rf -- "$clone/wp-content/plugins/$slug"
cp -a "$tmp/archive/$slug" "$clone/wp-content/plugins/$slug"
diff -r "$tmp/archive/$slug" "$clone/wp-content/plugins/$slug"
sql -e "CREATE DATABASE \`$db\` DEFAULT CHARACTER SET utf8mb4;"; created=1
sql -e "CREATE USER '$dbuser'@'localhost' IDENTIFIED BY '$dbpass';"; user_created=1
sql -e "GRANT ALL ON \`$db\`.* TO '$dbuser'@'localhost';"
wpcref config set DB_NAME "$db" >/dev/null; wpcref config set DB_USER "$dbuser" >/dev/null; wpcref config set DB_PASSWORD "$dbpass" >/dev/null; unset dbpass
wpcref db import "$tmp/source.sql" >/dev/null
port=8094; [[ "$CANDIDATE_STAGE" != upgraded ]] || port=8095; url="http://127.0.0.1:$port"
# Clear references in the cloned DB only, with the plugin disabled during
# setup, before any application cleanup, cron, or storage code can run.
for option in TZSEM_PRIVATE_UPLOAD_ROOT TZSEM_PRIVATE_UPLOAD_WEB_ROOT; do
  if wpcref config has "$option" >/dev/null 2>&1; then wpcref config delete "$option" >/dev/null; fi
done
wpcref config set WP_DEBUG true --raw >/dev/null; wpcref config set WP_DEBUG_DISPLAY false --raw >/dev/null
wpcref config set WP_DEBUG_LOG "$tmp/wp-debug.log" >/dev/null
for option in tzsem_private_uploads_dir tzsem_private_uploads_key upload_path upload_url_path; do
  if wpcref option get "$option" >/dev/null 2>&1; then wpcref option delete "$option" >/dev/null; fi
done
wpcref option update home "$url" >/dev/null; wpcref option update siteurl "$url" >/dev/null
# WordPress core admin avatars are an unrelated feature, not plugin egress.
# Make the synthetic clone's core configuration explicit; keep request observation and the firewall unchanged.
wpcref option update show_avatars 0 >/dev/null
[[ "$(wpcref option get show_avatars)" = 0 ]]
echo 'Fixture uses WordPress core avatars disabled (show_avatars=0); no external request suppression.'
# Count attempts before fixture transport filters can short-circuit them. No
# destinations or payloads are written, and no request is suppressed here.
egress_log="$tmp/full-egress.log"; : > "$egress_log"
observer="$clone/wp-content/mu-plugins/zzz-tzsem-full-egress-observer.php"
[[ ! -e "$observer" ]]; mkdir -p "$(dirname "$observer")"
cat > "$observer" <<'PHP'
<?php
define('TZSEM_FULL_EGRESS_OBSERVER_ACTIVE', true);
$tzsem_full_log = '__TZSEM_FULL_EGRESS_LOG__';
$tzsem_full_count = static function ($bucket) use ($tzsem_full_log) {
    if (false === file_put_contents($tzsem_full_log, $bucket . "\n", FILE_APPEND | LOCK_EX)) {
        throw new RuntimeException('Full Free fixture egress observer cannot write.');
    }
};
add_filter('http_request_args', static function ($args, $url) use ($tzsem_full_count) {
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), array('localhost', '127.0.0.1', '[::1]'), true)) {
        // Only fixed categories, never raw URL/host/path/query/arguments or customer data.
        $h = strtolower((string) $host);
        $target = in_array($h, array('api.wordpress.org','wordpress.org','downloads.wordpress.org'), true) ? 'wporg' : (in_array($h, array('secure.gravatar.com','gravatar.com'), true) ? 'gravatar' : (in_array($h, array('titanzero.io','titanzero.pro'), true) ? 'titan' : 'other'));
        $caller = 'core-other';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
            $file = $frame['file'] ?? ''; $name = $frame['function'] ?? '';
            if (false !== strpos($file, '/plugins/titan-zero-scheduling-enquiries-manager/')) { $caller = 'plugin'; break; }
            if (in_array($name, array('wp_ajax_dashboard_widgets','wp_dashboard_primary','wp_dashboard_cached_rss_widget','fetch_feed'), true)) { $caller = 'core-dashboard'; }
            elseif ('core-other' === $caller && in_array($name, array('wp_version_check','wp_update_plugins','wp_update_themes','_maybe_update_core','_maybe_update_plugins','_maybe_update_themes'), true)) { $caller = 'core-update'; }
        }
        $tzsem_full_count('wordpress-external:' . $target . ':' . $caller);
    }
    return $args;
}, PHP_INT_MIN, 2);
add_filter('tzsem_ai_connector_transport', static function ($pre) use ($tzsem_full_count) {
    $tzsem_full_count('titan-transport');
    return $pre;
}, PHP_INT_MIN, 1);
PHP
sed -i "s|__TZSEM_FULL_EGRESS_LOG__|$egress_log|" "$observer"
report_egress(){ printf 'FULL_EGRESS_PHASE %s %s rows=%s\n' "$CANDIDATE_STAGE" "$1" "$(wc -l < "$egress_log")"; LC_ALL=C sort "$egress_log" | uniq -c; }
wpc plugin is-active "$slug"
wpc eval 'if (!defined("TZSEM_FULL_EGRESS_OBSERVER_ACTIVE") || !TZSEM_FULL_EGRESS_OBSERVER_ACTIVE) { throw new RuntimeException("Missing egress observer"); }'
admin="tzsem-full-$id"; pass=$(openssl rand -hex 16)
admin_id=$(wpc user create "$admin" "$admin@example.test" --role=administrator --user_pass="$pass" --porcelain)
worker_id=$(wpc user create "tzsem-reader-$id" "tzsem-reader-$id@example.test" --role=subscriber --user_pass="$pass" --porcelain)
[[ "$admin_id" =~ ^[1-9][0-9]*$ && "$worker_id" =~ ^[1-9][0-9]*$ ]]
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$port" -t "$clone" > "$tmp/server.log" 2>&1 & server=$!
for _ in $(seq 1 30); do curl -fsS -o /dev/null "$url/" && break; sleep 1; done
kill -0 "$server"; curl -fsS -o /dev/null "$url/"
report_egress fixture-ready
run_checked(){ local name=$1 summary=$2; shift 2; local log="$tmp/$name.log"; "$@" 2>&1 | tee "$log"; if grep -q '^FAIL ' "$log"; then return 1; fi; grep -q "^Summary ($summary): [1-9][0-9]* passed, 0 failed" "$log"; printf '%s\t%s\t%s\n' "$CANDIDATE_STAGE" "$name" "$(sha256sum "$log" | cut -d' ' -f1)"; }
for item in "${wp_cases[@]}"; do
  if [[ "${item%%:*}" = portal-csrf-wp-tests.php ]]; then
    TZSEM_FULL_PORTAL_FIXTURE="$id" run_checked "${item%%:*}" "${item#*:}" wpc eval-file "$here/${item%%:*}" --user=1
  elif [[ "${item%%:*}" = customer-save-navigation-wp-tests.php ]]; then
    TZSEM_DISPOSABLE_WP_FIXTURE=1 run_checked "${item%%:*}" "${item#*:}" wpc eval-file "$here/${item%%:*}" --user=1
    grep -q '^Summary (customer-save-navigation-wp): 10 passed, 0 failed$' "$tmp/customer-save-navigation-wp-tests.php.log"
  elif [[ "${item%%:*}" = cancel-assistant-oracle-wp-tests.php ]]; then
    TZSEM_DISPOSABLE_WP_FIXTURE=1 run_checked "${item%%:*}" "${item#*:}" wpc eval-file "$here/${item%%:*}" --user=1
    grep -q '^Summary (cancel-assistant-oracle-wp): 30 passed, 0 failed$' "$tmp/cancel-assistant-oracle-wp-tests.php.log"
  elif [[ "${item%%:*}" = legacy-gateway-containment-wp-tests.php ]]; then
    # Only this disposable CLI process may need the mounted add-on classes explicitly.
    TZSEM_DISPOSABLE_WP_FIXTURE=1 TZSEM_LEGACY_FIXTURE_CLONE="$clone" TZSEM_LEGACY_FIXTURE_FILE="$here/legacy-gateway-containment-wp-tests.php" run_checked "${item%%:*}" "${item#*:}" wpc eval '
      $root=realpath(ABSPATH); $clone=getenv("TZSEM_LEGACY_FIXTURE_CLONE");
      if(!defined("WP_CLI")||!WP_CLI||"1"!==getenv("TZSEM_DISPOSABLE_WP_FIXTURE")||!is_string($root)||!is_string($clone)||$root!==realpath($clone)||!preg_match("~^/tmp/tzsem-full\\.[A-Za-z0-9]+/wp$~D",$root)){throw new RuntimeException("legacy fixture clone required");}
      $mounted=$root."/wp-content/plugins/titan-zero-scheduling-enquiries-manager";
      if(realpath($mounted)!==$mounted){throw new RuntimeException("legacy fixture mount required");}
      wp_set_current_user(1);
      $company=class_exists("TZSEM_Scoped_Store")&&TZSEM_Scoped_Store::company_id()>0;
      $cap=current_user_can("manage_options");
      printf("LEGACY_FIXTURE_PREFLIGHT company=%d owner=%d onboarding=%d missed_call=%d curl=%d\n",(int)$company,(int)$cap,(int)class_exists("TZSEM_Onboarding"),(int)class_exists("TZSEM_MissedCall"),(int)function_exists("curl_init"));
      if(!$company||!$cap){throw new RuntimeException("legacy fixture owner scope required");}
      foreach(array("TZSEM_Onboarding"=>"addons/core/onboarding.addon.php","TZSEM_MissedCall"=>"addons/messaging/missed-call.addon.php") as $class=>$relative){
        if(!class_exists($class,false)){ $file=$mounted."/".$relative; if(realpath($file)!==$file||!is_readable($file)){throw new RuntimeException("legacy fixture dependency missing");} require_once $file; }
        if(!class_exists($class,false)){throw new RuntimeException("legacy fixture dependency unavailable");}
      }
      echo "LEGACY_FIXTURE_PREFLIGHT mounted_dependencies=1\n";
      require getenv("TZSEM_LEGACY_FIXTURE_FILE");
    ' --user=1
    grep -q '^Summary (legacy-gateway-containment-wp): 14 passed, 0 failed$' "$tmp/legacy-gateway-containment-wp-tests.php.log"
  else
    run_checked "${item%%:*}" "${item#*:}" wpc eval-file "$here/${item%%:*}" --user=1
  fi
  report_egress "${item%%:*}"
done
for item in "${http_cases[@]}"; do run_checked "${item%%:*}" "${item#*:}" env B="$url" WP_ROOT="$clone" WP_CLI="$WP_CLI" bash "$here/${item%%:*}"; report_egress "${item%%:*}"; done
wpc eval-file "$here/free-local-ops-egress-check.php" > "$tmp/free-local-ops-egress.log" 2>&1; cat "$tmp/free-local-ops-egress.log"
if grep -q '^FAIL ' "$tmp/free-local-ops-egress.log"; then exit 1; fi
grep -q '^PASS free-local-egress: no WordPress HTTP attempt' "$tmp/free-local-ops-egress.log"
grep -q '^PASS free-local-egress: no hosted AI, pairing, plan check or suite-owner transport attempt' "$tmp/free-local-ops-egress.log"
report_egress local-smart-privacy
TZSEM_OFFLINE_BROWSER=1 WP_URL="$url" TZSEM_SETUP_ADMIN="$admin" TZSEM_SETUP_PASS="$pass" TZSEM_REPORT_READER="tzsem-reader-$id" node "$here/full-free-report-csv-browser.cjs"
report_egress report-browser
# Source-owned Get started consent/clear regression: no request interception in the measured mode.
setup_optin_log="$tmp/setup-optin-browser.log"
TZSEM_OFFLINE_BROWSER=1 WP_URL="$url" TZSEM_SETUP_ADMIN="$admin" TZSEM_SETUP_PASS="$pass" node "$here/setup-optin-browser.cjs" | tee "$setup_optin_log"
for marker in \
  'PASS fresh no-JS owner sees progress and discovery off and no hosted discovery link' \
  'PASS real nonce POST + redirect/reload persists explicit progress consent and local measures' \
  'PASS actual discovery POST + redirect/reload persists owner opt-in and local contextual link' \
  'PASS owner opt-out persists and hides measures/discovery; old record remains for deliberate clear' \
  'PASS clear while off stays empty after redirect/reload and retains actual manual checklist' \
  'PASS clear while on expressly stops recording and history stays empty on new GET, no JavaScript' \
  'PASS setup opt-in browser made zero external requests (observed, not blocked)'; do
  grep -Fxq "$marker" "$setup_optin_log"
done
report_egress setup-optin-browser
# Reset only the isolated clone company's wizard so both stages exercise all
# steps. Use the production company-scoped option API, not obsolete global keys.
wpc eval 'if (!class_exists("TZSEM_Scoped_Store") || TZSEM_Scoped_Store::company_id() < 1) { throw new RuntimeException("Missing fixture company"); } foreach (array("tz_sem_setup_draft", "tz_sem_setup_done", "tzsem_quick_setup_v1") as $key) { TZSEM_Scoped_Store::delete($key); if (null !== TZSEM_Scoped_Store::get($key, null)) { throw new RuntimeException("Fixture wizard reset failed"); } }' --user="$admin_id"
TZSEM_OFFLINE_BROWSER=1 WP_URL="$url" TZSEM_SETUP_ADMIN="$admin" TZSEM_SETUP_PASS="$pass" node "$here/smart-setup-browser.cjs"
report_egress setup-browser
public_pages=''
for sc in tz_sem_booking_page tzsem_enquiry_form tz_sem_client_portal tzsem_callback_form tzsem_ai_answer_box; do
  page=$(wpc post create --post_type=page --post_status=publish --post_title="$sc" --post_content="[$sc]" --porcelain)
  public_pages="$public_pages${public_pages:+,}$sc=$page"
  if [[ "$sc" = tz_sem_booking_page ]]; then wpc option update tz_sem_booking_page_id "$page" >/dev/null; fi
done
TZSEM_OFFLINE_BROWSER=1 SCREEN_CHECK_URL="$url" SCREEN_CHECK_USER="$admin" SCREEN_CHECK_PASS="$pass" SCREEN_CHECK_PUBLIC="$public_pages" SCREEN_CHECK_OUT="$tmp/screen" node "$here/screen-check.cjs" | tee "$tmp/screen.log"
report_egress all-screen-browser
# Reuse the real public pages and seed one approved local FAQ on this disposable clone only.
answer_fixture_log="$tmp/answer-box-fixture.log"
TZSEM_FULL_ANSWER_FIXTURE="$id" TZSEM_FULL_ANSWER_PAGES="$public_pages" wpc eval-file "$here/answer-box-handoff-browser-fixture.php" --user=1 | tee "$answer_fixture_log"
grep -Fxq 'PASS actual approved FAQ and tracked local handoff pages seeded in private Free clone' "$answer_fixture_log"
if grep -q '^FAIL ' "$answer_fixture_log"; then exit 1; fi
for label in ANSWER BOOKING ENQUIRY; do
  key="TZSEM_${label}_PAGE"
  [[ "$(grep -c "^$key=" "$answer_fixture_log")" = 1 ]]
  value=$(sed -n "s/^$key=//p" "$answer_fixture_log")
  [[ "$value" = "$url/"* && "$value" =~ ^http://127\.0\.0\.1:809[45]/\?page_id=[1-9][0-9]*$ ]]
  printf -v "$key" '%s' "$value"
done
report_egress answer-box-fixture
answer_browser_log="$tmp/answer-box-browser.log"
TZSEM_OFFLINE_BROWSER=1 WP_URL="$url" TZSEM_ANSWER_PAGE="$TZSEM_ANSWER_PAGE" TZSEM_BOOKING_PAGE="$TZSEM_BOOKING_PAGE" TZSEM_ENQUIRY_PAGE="$TZSEM_ENQUIRY_PAGE" \
  node "$here/answer-box-handoff-browser.cjs" | tee "$answer_browser_log"
for marker in \
  'PASS no-JavaScript keyboard question submits on same local page and shows approved answer' \
  'PASS mobile and tablet width without widget overflow' \
  'PASS uncertain/sensitive question refuses and shows local booking and enquiry handoffs' \
  'PASS keyboard booking link lands on actual tracked local page' \
  'PASS keyboard enquiry link lands on actual tracked local page' \
  'PASS Answer Box made zero external browser requests (observed, not blocked)'; do
  grep -Fxq "$marker" "$answer_browser_log"
done
report_egress answer-box-browser
unset pass
grep -Eq '^Summary \(screen-check\): [1-9][0-9]* screens, 0 findings ' "$tmp/screen.log"
node -e 'const fs=require("node:fs"),r=JSON.parse(fs.readFileSync(process.argv[1],"utf8")); if (!Array.isArray(r.screens)||!r.screens.length||!Array.isArray(r.findings)||r.findings.length) process.exit(1); console.log("Verified screen report: "+JSON.stringify(r));' "$tmp/screen/screen-check.json"
php "$here/debug-log-report.php" "$tmp/wp-debug.log" --fail-on=warning --label="full Free $CANDIDATE_STAGE"
report_egress final
[[ -f "$egress_log" && -r "$egress_log" && ! -s "$egress_log" ]] || { echo "FAIL [$CANDIDATE_STAGE] external WordPress or Titan transport attempted"; exit 1; }
echo "PASS [$CANDIDATE_STAGE] full clone external WordPress and Titan transport attempts zero"
diff -r "$tmp/archive/$slug" "$clone/wp-content/plugins/$slug"
