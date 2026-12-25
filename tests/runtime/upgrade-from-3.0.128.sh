#!/usr/bin/env bash
# Upgrade and downgrade check on a disposable site:
#   1. install the v3.0.128 source (git commit BASE_SHA, read with git archive, not a checkout)
#   2. seed bookings and settings on 3.0.128
#   3. replace the plugin folder with this checkout, deactivate and reactivate, verify the data is unchanged
#   4. put v3.0.128 back, reactivate, verify again (downgrade)
# WordPress does not run the activation hook on a file-replacement update; deactivate and reactivate is the
# closest reproducible equivalent, and it is what the plugin's install routines run on.
#
# Usage: tests/runtime/upgrade-from-3.0.128.sh      Env: SAME_VERSION_OK (default 1, same-version release ZIP), BASE_SHA (default 22dc106^), BASE_ZIP (release ZIP path at BASE_SHA), WP_CLI, TZSEM_RT_DB_ADMIN, UPGRADE_MULTISITE=1 (provision a network with a second site, seed both sites, and run the same upgrade and downgrade on each), UPGRADE_E2E=1 (after the upgrade, serve the upgraded site on UPGRADE_E2E_PORT, default 8090, and run the customer journeys over HTTP: oversell-http-tests.sh, customer-cancel-http-tests.sh and customer-reschedule-http-tests.sh), TZSEM_RT_WP_VERSION (WordPress core for the disposable site; empty means latest)
# Exit:  0 all upgrade checks passed; 1 a check failed; 3 prerequisites missing.
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
NEW_PLUGIN_SOURCE="$(cd "$HERE/../../titan-zero-scheduling-enquiries-manager" && pwd)"
REPO_DIR="$(git -C "$HERE" rev-parse --show-toplevel 2>/dev/null)"
# The base is a real earlier release, read from git history. The default is the v3.0.128 release ZIP, read from the
# commit before its extraction (22dc106^). This checkout is also 3.0.128, so SAME_VERSION_OK defaults to 1 and the
# check asserts which source folder is loaded rather than the version string (issue #194, issue #349).
BASE_SHA="${BASE_SHA:-22dc106^}"
BASE_ZIP="${BASE_ZIP:-titan-zero-trades-front-desk-3.0.128-r16.zip}"
SAME_VERSION_OK="${SAME_VERSION_OK:-1}"
WP_CLI="${WP_CLI:-wp}"
PORT="${PORT:-8080}"
WORK="$(mktemp -d /tmp/tzsem-upg.XXXXXX)"
OLD_DIR="$WORK/old"
mkdir -p "$OLD_DIR" "$WORK/wp"
LOG="$WORK/upgrade.log"
PLUGIN_LINK=""
SERVER_PID=""
NEW_PLUGIN="$NEW_PLUGIN_SOURCE"
EXPECTED_CANDIDATE_ZIP_SHA="${CANDIDATE_ZIP_SHA:-}"
CANDIDATE_ZIP_SHA=""

say() { echo "$*" | tee -a "$LOG"; }
cleanup() {
  if [ -n "$SERVER_PID" ]; then pkill -P "$SERVER_PID" 2>/dev/null; kill "$SERVER_PID" 2>/dev/null; fi
  if [ -n "${DB:-}" ]; then mysql -u"${TZSEM_RT_DB_ADMIN:-root}" -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null; fi
  rm -rf "$WORK/wp"
}
trap cleanup EXIT

$WP_CLI --allow-root --version >/dev/null 2>&1 || { say "SKIP upgrade -- WP-CLI not runnable"; exit 3; }
command -v mysql >/dev/null 2>&1 && mysql -u"${TZSEM_RT_DB_ADMIN:-root}" -e 'SELECT 1' >/dev/null 2>&1 || { say "SKIP upgrade -- no reachable MySQL"; exit 3; }
[ -n "$REPO_DIR" ] || { say "SKIP upgrade -- not inside a git checkout"; exit 3; }

# Release acceptance can upgrade to the exact package built earlier in the same job. Ordinary source-upgrade
# coverage keeps using the checkout as before.
if [ -n "${NEW_PLUGIN_ZIP:-}" ]; then
  [ -f "$NEW_PLUGIN_ZIP" ] || { say "FAIL upgrade -- candidate ZIP not found: $NEW_PLUGIN_ZIP"; exit 1; }
  CANDIDATE_ZIP_SHA="$(sha256sum "$NEW_PLUGIN_ZIP" | cut -d' ' -f1)"
  if [ -n "$EXPECTED_CANDIDATE_ZIP_SHA" ] && [ "$CANDIDATE_ZIP_SHA" != "$EXPECTED_CANDIDATE_ZIP_SHA" ]; then
    say "FAIL upgrade -- candidate ZIP digest differs from the candidate build"
    exit 1
  fi
  mkdir -p "$WORK/candidate"
  unzip -q "$NEW_PLUGIN_ZIP" -d "$WORK/candidate" || { say "FAIL upgrade -- candidate ZIP could not be unpacked"; exit 1; }
  NEW_PLUGIN="$WORK/candidate/titan-zero-scheduling-enquiries-manager"
  [ -f "$NEW_PLUGIN/titan-zero-scheduling-enquiries-manager.php" ] || { say "FAIL upgrade -- candidate ZIP has no plugin main file"; exit 1; }
  say "Candidate ZIP sha256: $CANDIDATE_ZIP_SHA"
fi

# 1. Earlier release from git history, extracted into a new empty folder. BASE_ZIP is a release archive committed at
#    BASE_SHA; without it the folder is read from the commit with git archive.
if [ -n "$BASE_ZIP" ]; then
  git -C "$REPO_DIR" show "$BASE_SHA:$BASE_ZIP" > "$WORK/base.zip" 2>/dev/null || { say "FAIL upgrade -- cannot read $BASE_ZIP at $BASE_SHA"; exit 1; }
  unzip -q "$WORK/base.zip" -d "$OLD_DIR" || { say "FAIL upgrade -- cannot unzip $BASE_ZIP"; exit 1; }
else
  git -C "$REPO_DIR" archive "$BASE_SHA" titan-zero-trades-front-desk | tar -x -C "$OLD_DIR" || { say "FAIL upgrade -- cannot read $BASE_SHA"; exit 1; }
fi
# Releases before the identifier rename (2026-12-13) ship in the folder titan-zero-trades-front-desk; the site links whichever build is under test
# at the current folder name, so WordPress sees one plugin swapped in place.
OLD_PLUGIN="$OLD_DIR/titan-zero-trades-front-desk"
[ -d "$OLD_PLUGIN" ] || { say "FAIL upgrade -- base archive has no titan-zero-trades-front-desk folder"; exit 1; }
OLD_MAIN="$(grep -l 'Plugin Name:' "$OLD_PLUGIN"/*.php 2>/dev/null | head -1)"
OLD_VER="$(sed -n 's/^.*Version: *//p' "$OLD_MAIN" | head -1)"
NEW_VER="$(sed -n 's/^.*Version: *//p' "$NEW_PLUGIN/titan-zero-scheduling-enquiries-manager.php" | head -1)"
say "Baseline $BASE_SHA${BASE_ZIP:+ ($BASE_ZIP)} reports version $OLD_VER; this checkout reports $NEW_VER"
# Safety: the base must be a different version, otherwise the check does not exercise an upgrade.
# SAME_VERSION_OK=1 allows a same-version base (the 3.0.128 release ZIP against a 3.0.128 checkout). The folder swap is
# still checked by the schema step, which asserts the loaded source folder (CURRENT_SRC), not the version string.
[ -n "$OLD_VER" ] || { say "FAIL upgrade -- base version is empty"; exit 1; }
if [ "$OLD_VER" = "$NEW_VER" ] && [ "${SAME_VERSION_OK:-0}" != 1 ]; then
  say "FAIL upgrade -- base version '$OLD_VER' must differ from this checkout '$NEW_VER' (set SAME_VERSION_OK=1 for a same-version release ZIP)"; exit 1
fi

# 2. Site on the old plugin.
# End-to-end run on the upgraded site (issue #462): the site is served by PHP's built-in server on its own port, so its
# URL must be that address from the start (WordPress stores it at install).
E2E="${UPGRADE_E2E:-0}"
if [ "$E2E" = 1 ]; then
  [ "${UPGRADE_MULTISITE:-0}" = 1 ] && { say "FAIL upgrade -- UPGRADE_E2E=1 runs on a single site only"; exit 3; }
  E2E_PORT="${UPGRADE_E2E_PORT:-8090}"
  export TZSEM_RT_URL="http://127.0.0.1:$E2E_PORT"
  say "End-to-end run after the upgrade: UPGRADE_E2E=1 on $TZSEM_RT_URL"
fi
[ -n "${TZSEM_RT_WP_VERSION:-}" ] && say "WordPress core for the disposable site: $TZSEM_RT_WP_VERSION"
MS_ARGS=()
if [ "${UPGRADE_MULTISITE:-0}" = 1 ]; then MS_ARGS=(--multisite); say "Network (multisite) run: UPGRADE_MULTISITE=1"; fi
PROV="$("$HERE/provision-wp-site.sh" "$WORK/wp" "$OLD_PLUGIN" "${MS_ARGS[@]}" 2>>"$LOG")" || { say "FAIL provision -- see $LOG"; exit 1; }
eval "$(echo "$PROV" | grep '^TZSEM_RT_')"
DB="$TZSEM_RT_DB_NAME"
PLUGIN_LINK="$WORK/wp/wp-content/plugins/titan-zero-scheduling-enquiries-manager"
say "PASS provision on $OLD_VER${MS_ARGS:+ (multisite)}"

# Network run (issue #430): a second site with its own tables and its own activation, so the upgrade is proven across sites,
# not on the main site only. Its lines carry "[site 2]".
SITE2_URL=""
if [ "${UPGRADE_MULTISITE:-0}" = 1 ]; then
  $WP_CLI --allow-root --path="$WORK/wp" site create --slug=second --title="Second site" --email=rt-second@example.test --quiet 2>>"$LOG" || { say "FAIL second site -- could not create it; see $LOG"; exit 1; }
  SITE2_URL="${TZSEM_RT_URL%/}/second/"
  $WP_CLI --allow-root --path="$WORK/wp" --url="$SITE2_URL" plugin activate titan-zero-scheduling-enquiries-manager --user=1 --quiet 2>>"$LOG" || { say "FAIL second site -- activation on $OLD_VER failed; see $LOG"; exit 1; }
  say "PASS [site 2] second site created and the plugin activated on it"
fi
site2() { sed -u 's/^\(PASS\|FAIL\|GAP\|SKIP\) /\1 [site 2] /'; }

FP="$WORK/fingerprint.json"
run_php() { TZSEM_RT_PHASE="$1" TZSEM_RT_FINGERPRINT="$FP" TZSEM_RT_EXPECT_DIR="$CURRENT_SRC" $WP_CLI --allow-root --path="$WORK/wp" eval-file "$HERE/upgrade-seed-verify.php" --user=1 2>/dev/null | tee -a "$LOG"; }
run_php2() { TZSEM_RT_PHASE="$1" TZSEM_RT_FINGERPRINT="$WORK/fingerprint-site2.json" TZSEM_RT_EXPECT_DIR="$CURRENT_SRC" $WP_CLI --allow-root --path="$WORK/wp" --url="$SITE2_URL" eval-file "$HERE/upgrade-seed-verify.php" --user=1 2>/dev/null | site2 | tee -a "$LOG"; }
# Schema check on the active folder: expected version from the plugin header, and the current release's tables when asked.
run_schema() { # expected version, check tables (1 or 0)
  TZSEM_RT_PHASE=schema TZSEM_RT_EXPECT_DIR="$CURRENT_SRC" TZSEM_RT_EXPECT_VERSION="$1" TZSEM_RT_CHECK_TABLES="$2" $WP_CLI --allow-root --path="$WORK/wp" eval-file "$HERE/upgrade-seed-verify.php" --user=1 2>/dev/null | tee -a "$LOG"
  if [ -n "$SITE2_URL" ]; then
    TZSEM_RT_PHASE=schema TZSEM_RT_EXPECT_DIR="$CURRENT_SRC" TZSEM_RT_EXPECT_VERSION="$1" TZSEM_RT_CHECK_TABLES="$2" $WP_CLI --allow-root --path="$WORK/wp" --url="$SITE2_URL" eval-file "$HERE/upgrade-seed-verify.php" --user=1 2>/dev/null | site2 | tee -a "$LOG"
  fi
}
CURRENT_SRC="$OLD_PLUGIN"
# The booking data seed and verify use the 3.x booking schema (includes/class-tzfd-tables.php in 3.x releases before the identifier rename). A base that does not have it
# (the 2.0.1 release keeps bookings in its own tables) gets the version and table checks only, and the log says so.
SEEDED=0
if [ -f "$OLD_PLUGIN/includes/class-tzfd-tables.php" ]; then
  say "--- seed on $OLD_VER"
  run_php seed
  grep -q '^PASS seed' "$LOG" || { say "FAIL seed -- see $LOG"; exit 1; }
  if [ -n "$SITE2_URL" ]; then
    run_php2 seed
    grep -q '^PASS \[site 2\] seed' "$LOG" || { say "FAIL [site 2] seed -- see $LOG"; exit 1; }
  fi
  SEEDED=1
else
  say "SKIP data seed and verify -- base $OLD_VER has no includes/class-tzfd-tables.php (its own booking schema); carry-over needs an owner decision (issue #194)"
fi

# Location registry (issue #369, T4). The base has no location store, so its site must hold no location options. The
# 3.x code writes a registry after the upgrade, and the same raw options must read back identical after the downgrade.
LOC_FP="$WORK/locations-fingerprint.json"
run_loc() { # phase, check the 3.x location API (1 or 0)
  TZSEM_RT_PHASE="$1" TZSEM_RT_LOC_FINGERPRINT="$LOC_FP" TZSEM_RT_LOC_API="$2" $WP_CLI --allow-root --path="$WORK/wp" eval-file "$HERE/upgrade-seed-verify.php" --user=1 2>/dev/null | tee -a "$LOG"
}
say "--- location registry on $OLD_VER"
run_loc locbase 0

# 3. Upgrade: replace the plugin folder, deactivate, reactivate.
swap_to() { # folder
  CURRENT_SRC="$1"
  # Deactivate before the swap: releases before the identifier rename have a different main file name, so after the
  # swap the active entry would name a file that is gone. --skip-plugins keeps the outgoing build's code from loading
  # here, as on main where the swap came first: 3.0.128 deletes a stored AI key when its code runs without the
  # migration flag that this build sets on activation.
  $WP_CLI --allow-root --path="$WORK/wp" plugin deactivate titan-zero-scheduling-enquiries-manager --skip-plugins --quiet 2>>"$LOG" || return 1
  if [ -n "$SITE2_URL" ]; then
    $WP_CLI --allow-root --path="$WORK/wp" --url="$SITE2_URL" plugin deactivate titan-zero-scheduling-enquiries-manager --skip-plugins --quiet 2>>"$LOG" || return 1
  fi
  rm -f "$PLUGIN_LINK" && ln -s "$1" "$PLUGIN_LINK" || return 1
  $WP_CLI --allow-root --path="$WORK/wp" plugin activate titan-zero-scheduling-enquiries-manager --user=1 --quiet 2>>"$LOG" || return 1
  if [ -n "$SITE2_URL" ]; then
    $WP_CLI --allow-root --path="$WORK/wp" --url="$SITE2_URL" plugin activate titan-zero-scheduling-enquiries-manager --user=1 --quiet 2>>"$LOG" || return 1
  fi
}
say "--- upgrade to this checkout ($NEW_VER)"
swap_to "$NEW_PLUGIN" || { say "FAIL upgrade -- activation on $NEW_VER failed; see $LOG"; exit 1; }
run_schema "$NEW_VER" 1
if [ "$SEEDED" = 1 ]; then run_php verify; [ -z "$SITE2_URL" ] || run_php2 verify; fi
say "--- location registry written on $NEW_VER"
run_loc locseed 1
run_loc locverify 1

# 3b. Customer journeys over HTTP on the upgraded site (issue #462): booking with the slot hold and oversell prevention,
#     customer cancel through the signed link and the customer outbox, and reschedule with the outbox and the reminder
#     queue. The same scripts as the fresh-site CI step; each prints PASS and FAIL lines into this log, and a script that
#     exits non-zero without a FAIL line is counted as a failure here. The downgrade below then runs on the site those
#     journeys used, so the seeded data must survive real customer activity as well.
if [ "$E2E" = 1 ]; then
  say "--- end to end on the upgraded site ($NEW_VER, upgraded from $OLD_VER)"
  if [ "${TZSEM_FULL_FREE_ACCEPTANCE:-0}" = 1 ]; then
    # The full disposable candidate uses explicit queue workers; keep background cron
    # from racing the pending-event, receipt-failure and lease-recovery assertions.
    [[ "$WORK/wp" =~ ^/tmp/tzsem-upg\.[[:alnum:]]+/wp$ && ! -L "$WORK/wp" ]] || { say "FAIL [upgraded] invalid disposable cron scope"; exit 1; }
    CONFIG_PATH="$($WP_CLI --allow-root --path="$WORK/wp" config path)" || { say "FAIL [upgraded] missing fixture config path"; exit 1; }
    [[ "$CONFIG_PATH" = "$WORK/wp/wp-config.php" && -f "$CONFIG_PATH" && ! -L "$CONFIG_PATH" && "$(realpath -e "$CONFIG_PATH")" = "$CONFIG_PATH" ]] || { say "FAIL [upgraded] invalid disposable config path"; exit 1; }
    if $WP_CLI --allow-root --path="$WORK/wp" config has DISABLE_WP_CRON --type=constant >/dev/null 2>&1; then say "FAIL [upgraded] unexpected preexisting cron configuration"; exit 1; fi
    $WP_CLI --allow-root --path="$WORK/wp" --skip-plugins --skip-themes eval 'if ( defined( "DISABLE_WP_CRON" ) ) { exit(1); }' || { say "FAIL [upgraded] cron constant not initially absent"; exit 1; }
    $WP_CLI --allow-root --path="$WORK/wp" config set DISABLE_WP_CRON true --raw >/dev/null || { say "FAIL [upgraded] could not isolate background cron"; exit 1; }
    $WP_CLI --allow-root --path="$WORK/wp" --skip-plugins --skip-themes eval 'if ( ! defined( "DISABLE_WP_CRON" ) || true !== DISABLE_WP_CRON ) { exit(1); }' || { say "FAIL [upgraded] background cron readback"; exit 1; }
  fi
  ( cd "$WORK/wp" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$E2E_PORT" -t "$WORK/wp" ) > "$WORK/server.log" 2>&1 < /dev/null &
  SERVER_PID=$!
  code=""
  for i in $(seq 1 30); do code="$(curl -s -o /dev/null -w '%{http_code}' "$TZSEM_RT_URL/" || true)"; [ "$code" = "200" ] && break; sleep 1; done
  if [ "$code" != "200" ]; then
    say "FAIL [upgraded] web server -- $TZSEM_RT_URL/ answered '${code:-none}'"
  else
    say "PASS [upgraded] web server answers on the upgraded site"
    for script in oversell-http-tests.sh customer-cancel-http-tests.sh customer-reschedule-http-tests.sh; do
      say "--- $script on the upgraded site"
      B="$TZSEM_RT_URL" WP_ROOT="$WORK/wp" WP_CLI="$WP_CLI" bash "$HERE/$script" > "$WORK/e2e.out" 2>&1
      rc=$?
      tee -a "$LOG" < "$WORK/e2e.out"
      if [ "$rc" -ne 0 ] && ! grep -q '^FAIL ' "$WORK/e2e.out"; then say "FAIL [upgraded] $script -- exit status $rc with no FAIL line"; fi
    done
    if [ "${TZSEM_FULL_FREE_ACCEPTANCE:-0}" = 1 ]; then
      [ -r "$WORK/server.log" ] || { say "FAIL [upgraded] missing HTTP fixture server log"; exit 1; }
      if grep -Fq 'POST /wp-cron.php?doing_wp_cron=' "$WORK/server.log"; then say "FAIL [upgraded] unsolicited background WP-Cron in deterministic HTTP fixture"; exit 1; fi
      say "PASS [upgraded] deterministic HTTP fixture had no unsolicited background WP-Cron"
    fi
    if [ "${UPGRADE_CANDIDATE_BROWSER:-0}" = 1 ]; then
      if [ -z "$CANDIDATE_ZIP_SHA" ] || [ -z "${NEW_PLUGIN_ZIP:-}" ]; then
        say "FAIL [upgraded] candidate browser journey requires NEW_PLUGIN_ZIP"
      else
        say "--- same candidate ZIP browser journey with operating-system egress denied"
        CANDIDATE_ZIP="$NEW_PLUGIN_ZIP" CANDIDATE_ZIP_SHA="$CANDIDATE_ZIP_SHA" CANDIDATE_STAGE=upgraded \
          WP_ROOT="$WORK/wp" WP_URL="$TZSEM_RT_URL" WP_CLI="$WP_CLI" \
          bash "$HERE/free-candidate-browser-journey.sh" > "$WORK/e2e-browser.out" 2>&1
        rc=$?
        tee -a "$LOG" < "$WORK/e2e-browser.out"
        if [ "$rc" -ne 0 ] && ! grep -q '^FAIL ' "$WORK/e2e-browser.out"; then
          say "FAIL [upgraded] candidate browser journey -- exit status $rc with no FAIL line"
        fi
      fi
    fi
    if [ "${TZSEM_FULL_FREE_ACCEPTANCE:-0}" = 1 ]; then
      if [ -z "$CANDIDATE_ZIP_SHA" ] || [ -z "${NEW_PLUGIN_ZIP:-}" ]; then
        say "FAIL [upgraded] full installed ZIP acceptance requires NEW_PLUGIN_ZIP"
      else
        CANDIDATE_ZIP="$NEW_PLUGIN_ZIP" CANDIDATE_ZIP_SHA="$CANDIDATE_ZIP_SHA" CANDIDATE_STAGE=upgraded \
          WP_ROOT="$WORK/wp" WP_URL="$TZSEM_RT_URL" WP_CLI="$WP_CLI" \
          TZSEM_FULL_STAGE_ROOT="$(realpath -e "$WORK/wp")" \
          bash "$HERE/full-free-candidate-acceptance.sh" > "$WORK/full-free.out" 2>&1
        rc=$?
        tee -a "$LOG" < "$WORK/full-free.out"
        if [ "$rc" -ne 0 ]; then say "FAIL [upgraded] full installed ZIP acceptance exited $rc"; fi
      fi
    fi
  fi
  if [ -n "$SERVER_PID" ]; then pkill -P "$SERVER_PID" 2>/dev/null; kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""; fi
  if [ "${TZSEM_FULL_FREE_ACCEPTANCE:-0}" = 1 ]; then
    [[ "$($WP_CLI --allow-root --path="$WORK/wp" config path)" = "$CONFIG_PATH" && -f "$CONFIG_PATH" && ! -L "$CONFIG_PATH" && "$(realpath -e "$CONFIG_PATH")" = "$CONFIG_PATH" ]] || { say "FAIL [upgraded] disposable config path changed"; exit 1; }
    $WP_CLI --allow-root --path="$WORK/wp" config delete DISABLE_WP_CRON >/dev/null || { say "FAIL [upgraded] remove temporary cron configuration"; exit 1; }
    if $WP_CLI --allow-root --path="$WORK/wp" config has DISABLE_WP_CRON --type=constant >/dev/null 2>&1; then say "FAIL [upgraded] temporary cron configuration retained"; exit 1; fi
    $WP_CLI --allow-root --path="$WORK/wp" --skip-plugins --skip-themes eval 'if ( defined( "DISABLE_WP_CRON" ) ) { exit(1); }' || { say "FAIL [upgraded] cron constant not restored absent"; exit 1; }
    say "PASS [upgraded] temporary deterministic cron configuration restored absent"
  fi
fi

# 4. Downgrade back to the old folder: the same data must still read.
say "--- downgrade back to $OLD_VER"
swap_to "$OLD_PLUGIN" || { say "FAIL downgrade -- activation on $OLD_VER failed; see $LOG"; exit 1; }
run_schema "$OLD_VER" 0
if [ "$SEEDED" = 1 ]; then run_php verify; [ -z "$SITE2_URL" ] || run_php2 verify; fi
run_loc locverify 0

FAILS=$(grep -c '^FAIL ' "$LOG")
PASSES=$(grep -c '^PASS ' "$LOG")
GAPS=$(grep -c '^GAP ' "$LOG")
say "Summary (upgrade $OLD_VER -> $NEW_VER and back): $PASSES passed, $FAILS failed, $GAPS gap(s) (log: $LOG)"
[ "$FAILS" -eq 0 ] || exit 1
exit 0
