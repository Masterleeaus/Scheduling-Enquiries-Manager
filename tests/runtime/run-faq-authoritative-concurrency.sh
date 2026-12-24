#!/usr/bin/env bash
set -euo pipefail
: "${WP_DIR:?disposable WP_DIR required}" "${WP_CLI:?WP CLI phar required}" "${TZSEM_FAQ_TEST_ALLOW:?fixture consent required}"
[[ "$TZSEM_FAQ_TEST_ALLOW" = 1 ]]
root=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
tmp=$(mktemp -d); c=$((100000000 + RANDOM*1000 + RANDOM)); signal="$tmp/faq"; pid=''; seeded=0
w(){ php "$WP_CLI" --allow-root --path="$WP_DIR" eval-file "$root/faq-authoritative-concurrency-wp.php" "$1" "$c" "$signal"; }
cleanup(){ if [[ -n "$pid" ]]; then touch "$signal.release"; wait "$pid" || true; fi; if [[ "$seeded" = 1 ]]; then w cleanup || true; fi; rm -rf -- "$tmp"; }
trap cleanup EXIT
w seed; seeded=1
w hold & pid=$!
for i in $(seq 1 100); do [[ -f "$signal.held" ]] && break; sleep .1; done
[[ -f "$signal.held" ]]
sleep 11
w race
touch "$signal.release"; wait "$pid"; pid=''
w stale
if [[ "${TZSEM_FAQ_REQUIRE_PERSISTENT:-0}" == 1 ]]; then w poison-seed; fi
w cache
w cleanup; seeded=0
echo 'PASS FAQ authoritative concurrent writer, CAS and stale options-cache checks'
