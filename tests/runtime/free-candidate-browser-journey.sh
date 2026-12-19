#!/usr/bin/env bash
# Drive the installed candidate through a real browser under per-process OS egress denial.
# The restricted uid runs both PHP and Chromium; loopback stays available for WordPress and its local database.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
WP_ROOT="${WP_ROOT:?set WP_ROOT to the disposable WordPress root}"
SOURCE_WP_ROOT="$WP_ROOT"
WP_CLI="${WP_CLI:-wp}"
ZIP="${CANDIDATE_ZIP:?set CANDIDATE_ZIP to the built candidate ZIP}"
EXPECTED_SHA="${CANDIDATE_ZIP_SHA:?set CANDIDATE_ZIP_SHA from the candidate build step}"
STAGE="${CANDIDATE_STAGE:-candidate}"
NODE_PATH="${NODE_PATH:?set NODE_PATH to the installed Playwright module}"
PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:?set the installed Playwright browser path}"
PORT="${FREE_CANDIDATE_BROWSER_PORT:-8091}"
PHP_BIN="${PHP_BIN:-php}"
ZIP_SHA="$(sha256sum "$ZIP" | awk '{print $1}')"

if [ "$ZIP_SHA" != "$EXPECTED_SHA" ]; then
  echo "FAIL [$STAGE] candidate ZIP digest mismatch: expected $EXPECTED_SHA, got $ZIP_SHA"
  exit 1
fi
[ -r "$WP_ROOT/wp-config.php" ] || { echo "FAIL [$STAGE] WordPress config is unreadable"; exit 1; }
[ -r "$PLAYWRIGHT_BROWSERS_PATH" ] || { echo "FAIL [$STAGE] Playwright browser cache is missing"; exit 1; }

NOBODY_UID="$(id -u nobody)"
NOBODY_GROUP="$(id -gn nobody)"
RESOLVER_UID="$(id -u systemd-resolve 2>/dev/null || true)"
RUNTIME_TMP="$(mktemp -d /tmp/tzsem-candidate.XXXXXX)"
chmod 755 "$RUNTIME_TMP"
trap 'rm -rf "$RUNTIME_TMP"' EXIT
NOBODY_HOME="$RUNTIME_TMP/home"
mkdir -p "$NOBODY_HOME/.wp-cli/cache" "$RUNTIME_TMP/tmp"
chmod 700 "$NOBODY_HOME" "$NOBODY_HOME/.wp-cli" "$NOBODY_HOME/.wp-cli/cache" "$RUNTIME_TMP/tmp"
sudo chown -R nobody:"$NOBODY_GROUP" "$NOBODY_HOME" "$RUNTIME_TMP/tmp"

OBSERVER_LOG="$RUNTIME_TMP/outbound-attempts.log"

wp_cli() { $WP_CLI --allow-root --path="$WP_ROOT" "$@"; }
OLD_HOME="$(wp_cli option get home)"
OLD_SITEURL="$(wp_cli option get siteurl)"
OLD_CRON=""
HAD_CRON=0
if OLD_CRON="$(wp_cli config get DISABLE_WP_CRON --type=constant 2>/dev/null)"; then HAD_CRON=1; fi

# Run the browser-facing site and helper scripts under /tmp so nobody does not need access to /home/runner.
RUNTIME_WP_ROOT="$RUNTIME_TMP/wp-site"
cp -a "$SOURCE_WP_ROOT" "$RUNTIME_WP_ROOT"
WP_ROOT="$RUNTIME_WP_ROOT"
PLUGIN_SLUG=titan-zero-scheduling-enquiries-manager
PLUGIN_LINK="$WP_ROOT/wp-content/plugins/$PLUGIN_SLUG"
if [ "$STAGE" = upgraded ]; then
  # Materialize only the verified ZIP's active plugin in the disposable clone.
  # Keep the original site symlink and private extraction tree untouched.
  SOURCE_SITE="$(realpath "$SOURCE_WP_ROOT")"
  SOURCE_PLUGIN="$(readlink -f "$SOURCE_SITE/wp-content/plugins/$PLUGIN_SLUG")"
  EXPECTED_PLUGIN="$(dirname "$SOURCE_SITE")/candidate/$PLUGIN_SLUG"
  if [ ! -L "$PLUGIN_LINK" ] || [ "$SOURCE_PLUGIN" != "$EXPECTED_PLUGIN" ] ||
     [ ! -f "$SOURCE_PLUGIN/$PLUGIN_SLUG.php" ]; then
    echo "FAIL [$STAGE] active plugin is not the verified candidate ZIP extraction"
    exit 1
  fi
  if ! CANDIDATE_LINK="$(find "$SOURCE_PLUGIN" -type l -print -quit)" || [ -n "$CANDIDATE_LINK" ]; then
    echo "FAIL [$STAGE] candidate ZIP tree contains an unresolved link or cannot be inspected"
    exit 1
  fi
  rm -- "$PLUGIN_LINK"
  cp -a -- "$SOURCE_PLUGIN" "$PLUGIN_LINK"
fi
if [ -L "$PLUGIN_LINK" ]; then
  echo "FAIL [$STAGE] browser plugin path must be contained in the disposable site"
  exit 1
fi
RUNTIME_HELPERS="$RUNTIME_TMP/runtime"
mkdir -p "$RUNTIME_HELPERS"
cp "$HERE/free-candidate-browser-journey.cjs" "$HERE/oversell-state.php" "$HERE/customer-reschedule-state.php" "$RUNTIME_HELPERS/"
chmod -R a+rX "$WP_ROOT" "$RUNTIME_HELPERS"
MU_DIR="$WP_ROOT/wp-content/mu-plugins"
MU_FILE="$MU_DIR/zz-tzsem-free-candidate-egress-$$.php"

CHAIN4="TZC4$$"
CHAIN6="TZC6$$"
CHAIN4_CREATED=0
CHAIN6_CREATED=0
SERVER_PID=""
BROWSER_URL="http://127.0.0.1:$PORT"

cleanup() {
  set +e
  if [ -n "$SERVER_PID" ]; then
    sudo pkill -TERM -u nobody -f "php -S 127\\.0\\.0\\.1:$PORT" 2>/dev/null
    kill "$SERVER_PID" 2>/dev/null
    wait "$SERVER_PID" 2>/dev/null
    SERVER_PID=""
  fi
  if [ "$CHAIN4_CREATED" -eq 1 ]; then
    sudo iptables -D OUTPUT -j "$CHAIN4" 2>/dev/null
    sudo iptables -F "$CHAIN4" 2>/dev/null
    sudo iptables -X "$CHAIN4" 2>/dev/null
  fi
  if [ "$CHAIN6_CREATED" -eq 1 ]; then
    sudo ip6tables -D OUTPUT -j "$CHAIN6" 2>/dev/null
    sudo ip6tables -F "$CHAIN6" 2>/dev/null
    sudo ip6tables -X "$CHAIN6" 2>/dev/null
  fi
  wp_cli option update home "$OLD_HOME" >/dev/null 2>&1
  wp_cli option update siteurl "$OLD_SITEURL" >/dev/null 2>&1
  if [ "$HAD_CRON" -eq 1 ]; then
    wp_cli config set DISABLE_WP_CRON "$OLD_CRON" --raw >/dev/null 2>&1
  else
    wp_cli config delete DISABLE_WP_CRON >/dev/null 2>&1
  fi
  rm -f "$MU_FILE"
  sudo rm -rf "$RUNTIME_TMP"
}
trap cleanup EXIT

: > "$OBSERVER_LOG"
chmod 600 "$OBSERVER_LOG"
sudo chown nobody:"$NOBODY_GROUP" "$OBSERVER_LOG"
mkdir -p "$MU_DIR"
cat > "$MU_FILE" <<'PHP'
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_candidate_log = getenv( 'TZSEM_CANDIDATE_OBSERVER_LOG' );
$tzsem_candidate_record = static function ( $kind ) use ( $tzsem_candidate_log ) {
	if ( is_string( $tzsem_candidate_log ) && '' !== $tzsem_candidate_log ) {
		file_put_contents( $tzsem_candidate_log, $kind . "\n", FILE_APPEND | LOCK_EX );
	}
};
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $tzsem_candidate_record ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	if ( '' !== $host && ! in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
		$tzsem_candidate_record( 'wp_http' );
		return new WP_Error( 'tzsem_candidate_egress_denied', 'External HTTP is denied by the Free candidate acceptance harness.' );
	}
	return $pre;
}, PHP_INT_MAX, 3 );
add_filter( 'tzsem_ai_connector_transport', static function ( $pre, $request ) use ( $tzsem_candidate_record ) {
	$tzsem_candidate_record( 'ai_connector' );
	return array( 'error' => 'offline' );
}, PHP_INT_MAX, 2 );
PHP
chmod 644 "$MU_FILE"
wp_cli config set DISABLE_WP_CRON true --raw >/dev/null

# Keep the temporary site and its local code/config readable by the restricted browser/PHP account.
chmod -R a+rX "$WP_ROOT"
PLUGIN_MAIN="$PLUGIN_LINK/$PLUGIN_SLUG.php"
if ! sudo -u nobody test -r "$WP_ROOT/wp-config.php" || ! sudo -u nobody test -r "$PLUGIN_MAIN"; then
  echo "FAIL [$STAGE] restricted user cannot read the installed site or plugin"
  command -v namei >/dev/null 2>&1 && { namei -l "$WP_ROOT/wp-config.php"; namei -l "$PLUGIN_MAIN"; } || true
  exit 1
fi
wp_cli option update home "$BROWSER_URL" >/dev/null
wp_cli option update siteurl "$BROWSER_URL" >/dev/null

# Activation seeds the default calendar return URL from the site's original siteurl. This isolated browser site
# switches both WordPress URLs to its loopback-only origin after activation; keep that default return target aligned
# with the temporary origin so the browser exercises the normal confirmation outcome instead of WordPress rejecting
# a cross-host safe redirect and falling back to the admin login page. Only rebase rows that still point to the
# original site root, preserving any calendar-specific custom return page.
TZSEM_CANDIDATE_OLD_SITEURL="$OLD_SITEURL" wp_cli eval '
global $wpdb;
$tzsem_candidate_old_siteurl = getenv( "TZSEM_CANDIDATE_OLD_SITEURL" );
$tzsem_candidate_forms_table = $wpdb->prefix . TZSEM_Tables::FORMS;
$tzsem_candidate_rebased = $wpdb->update(
    $tzsem_candidate_forms_table,
    array( "fp_return_page" => home_url( "/" ) ),
    array( "fp_return_page" => $tzsem_candidate_old_siteurl )
);
if ( false === $tzsem_candidate_rebased ) {
    WP_CLI::error( "Could not rebase the disposable WordPress default booking return URL." );
}
' >/dev/null

sudo iptables -N "$CHAIN4"
CHAIN4_CREATED=1
sudo iptables -A "$CHAIN4" -o lo -j RETURN
sudo iptables -A "$CHAIN4" -m owner --uid-owner "$NOBODY_UID" -j REJECT
if [ -n "$RESOLVER_UID" ]; then sudo iptables -A "$CHAIN4" -m owner --uid-owner "$RESOLVER_UID" -j REJECT; fi
sudo iptables -A "$CHAIN4" -j RETURN
sudo iptables -I OUTPUT 1 -j "$CHAIN4"

sudo ip6tables -N "$CHAIN6"
CHAIN6_CREATED=1
sudo ip6tables -A "$CHAIN6" -o lo -j RETURN
sudo ip6tables -A "$CHAIN6" -m owner --uid-owner "$NOBODY_UID" -j REJECT
if [ -n "$RESOLVER_UID" ]; then sudo ip6tables -A "$CHAIN6" -m owner --uid-owner "$RESOLVER_UID" -j REJECT; fi
sudo ip6tables -A "$CHAIN6" -j RETURN
sudo ip6tables -I OUTPUT 1 -j "$CHAIN6"

# Preserve the aggregate gate; report individual rule counters so a shared resolver
# rejection can be distinguished from a direct restricted-workload rejection.
report_deny_counters() {
  echo "[$STAGE] firewall counters ($1): workload UID=$NOBODY_UID resolver UID=${RESOLVER_UID:-absent}"
  sudo iptables -nvxL "$CHAIN4" --line-numbers
  sudo ip6tables -nvxL "$CHAIN6" --line-numbers
}
report_deny_counters before_php

sudo -u nobody env \
  HOME="$NOBODY_HOME" \
  TMPDIR="$RUNTIME_TMP/tmp" \
  WP_CLI="$WP_CLI" \
  TZSEM_CANDIDATE_OBSERVER_LOG="$OBSERVER_LOG" \
  PHP_CLI_SERVER_WORKERS=4 \
  "$PHP_BIN" -S "127.0.0.1:$PORT" -t "$WP_ROOT" > "$RUNTIME_TMP/php-server.log" 2>&1 &
SERVER_PID=$!

HTTP_CODE=""
for _ in $(seq 1 30); do
  HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' "$BROWSER_URL/" || true)"
  [ "$HTTP_CODE" = "200" ] && break
  sleep 1
done
if [ "$HTTP_CODE" != "200" ]; then
  echo "FAIL [$STAGE] restricted PHP server returned ${HTTP_CODE:-none}"
  cat "$RUNTIME_TMP/php-server.log"
  exit 1
fi

report_deny_counters after_php_healthcheck

sudo -u nobody env \
  HOME="$NOBODY_HOME" \
  TMPDIR="$RUNTIME_TMP/tmp" \
  WP_CLI="$WP_CLI" \
  WP_ROOT="$WP_ROOT" \
  FREE_CANDIDATE_BROWSER_URL="$BROWSER_URL" \
  CANDIDATE_STAGE="$STAGE" \
  CANDIDATE_ZIP_SHA="$ZIP_SHA" \
  TZSEM_CANDIDATE_OBSERVER_LOG="$OBSERVER_LOG" \
  NODE_PATH="$NODE_PATH" \
  PLAYWRIGHT_BROWSERS_PATH="$PLAYWRIGHT_BROWSERS_PATH" \
  PATH="$PATH" \
  node "$RUNTIME_HELPERS/free-candidate-browser-journey.cjs"

report_deny_counters after_browser

if ! OBSERVER_COUNTS="$(sudo awk '
  $0 == "wp_http" { http++ }
  $0 == "ai_connector" { connector++ }
  END { printf "%d %d", http + 0, connector + 0 }
' "$OBSERVER_LOG")"; then
  echo "FAIL [$STAGE] could not read the complete outbound attempt log"
  exit 1
fi
if [[ ! "$OBSERVER_COUNTS" =~ ^[0-9]+[[:space:]][0-9]+$ ]]; then
  echo "FAIL [$STAGE] outbound attempt log returned an invalid count: $OBSERVER_COUNTS"
  exit 1
fi
read -r HTTP_ATTEMPTS CONNECTOR_ATTEMPTS <<< "$OBSERVER_COUNTS"
DROP4="$(sudo iptables -nvxL "$CHAIN4" | awk '$3 == "REJECT" { total += $1 } END { print total + 0 }')"
DROP6="$(sudo ip6tables -nvxL "$CHAIN6" | awk '$3 == "REJECT" { total += $1 } END { print total + 0 }')"
DROP4="${DROP4:-0}"
DROP6="${DROP6:-0}"
echo "[$STAGE] ZIP sha256: $ZIP_SHA"
echo "[$STAGE] external WordPress HTTP attempts: $HTTP_ATTEMPTS"
echo "[$STAGE] Titan connector transport attempts: $CONNECTOR_ATTEMPTS"
echo "[$STAGE] denied outbound packets (IPv4/IPv6): $DROP4/$DROP6"
if [ "$HTTP_ATTEMPTS" -ne 0 ] || [ "$CONNECTOR_ATTEMPTS" -ne 0 ] || [ "$DROP4" -ne 0 ] || [ "$DROP6" -ne 0 ]; then
  echo "FAIL [$STAGE] outbound activity was attempted while external egress was denied"
  exit 1
fi
echo "PASS [$STAGE] WordPress HTTP, Titan connector and OS egress attempts are zero"
