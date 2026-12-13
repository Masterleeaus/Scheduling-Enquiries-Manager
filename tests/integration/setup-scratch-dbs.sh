#!/usr/bin/env bash
# Creates the scratch databases used by the DB integration tests:
#   tzsem_lane_test    (tests/integration/contact-db-tests.php)
#   tzsem_triage_test  (tests/integration/enquiry-triage-db-test.php)
# Safe to re-run: uses CREATE DATABASE IF NOT EXISTS. The tests drop and recreate their own tables inside these databases only.
#
# Environment (all optional):
#   TZSEM_TEST_DB_HOST  server host (default 127.0.0.1)
#   TZSEM_TEST_DB_PORT  server TCP port (default 3306)
#   TZSEM_TEST_DB_USER  user with CREATE privilege (default root)
#   TZSEM_TEST_DB_PASS  password (default empty)
#
# Run from the repository root:
#   TZSEM_TEST_DB_PASS=root bash tests/integration/setup-scratch-dbs.sh
set -euo pipefail

host="${TZSEM_TEST_DB_HOST:-127.0.0.1}"
port="${TZSEM_TEST_DB_PORT:-3306}"
user="${TZSEM_TEST_DB_USER:-root}"
export MYSQL_PWD="${TZSEM_TEST_DB_PASS:-}"

if ! command -v mysql >/dev/null 2>&1; then
	echo "The mysql client is required to create the scratch databases." >&2
	exit 2
fi

for db in tzsem_lane_test tzsem_triage_test; do
	mysql --protocol=tcp -h "$host" -P "$port" -u "$user" \
		-e "CREATE DATABASE IF NOT EXISTS \`${db}\` DEFAULT CHARACTER SET utf8mb4;"
	echo "Scratch database ready: ${db} (${host}:${port})"
done
