#!/usr/bin/env bash
# Issue #3 gate: the free plugin ZIP is reproducible and carries no development files.
# Builds under UTC and Melbourne time with tools/release/build-zip.sh and compares SHA-256, then checks that
# scripts/build-package.sh gives the same archive.
# Run from anywhere: bash tests/release/reproducible-build-check.sh
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
plugin="$root/titan-zero-scheduling-enquiries-manager"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

TZ=UTC bash "$root/tools/release/build-zip.sh" "$plugin" "$work/first.zip" >/dev/null
TZ=Australia/Melbourne bash "$root/tools/release/build-zip.sh" "$plugin" "$work/second.zip" >/dev/null

first="$(sha256sum "$work/first.zip" | cut -d' ' -f1)"
second="$(sha256sum "$work/second.zip" | cut -d' ' -f1)"
if [ "$first" != "$second" ]; then
	echo "FAIL two builds differ: $first vs $second"
	exit 1
fi
echo "PASS two builds identical across UTC and Australia/Melbourne: $first"

# The documented release script must give the very archive CI tests (#543): same bytes, same hash.
TZ=Australia/Melbourne bash "$root/scripts/build-package.sh" "$work/package" >/dev/null
packaged="$(sha256sum "$work"/package/*.zip | cut -d' ' -f1)"
if [ "$packaged" != "$first" ]; then
	echo "FAIL scripts/build-package.sh and tools/release/build-zip.sh differ: $packaged vs $first"
	exit 1
fi
echo "PASS scripts/build-package.sh gives the same archive as tools/release/build-zip.sh: $packaged"

leaks="$(unzip -Z1 "$work/first.zip" | grep -E '(^|/)(\.git|\.github|tests|node_modules|\.DS_Store|__MACOSX)(/|$)' || true)"
if [ -n "$leaks" ]; then
	echo "FAIL development files in package:"
	echo "$leaks"
	exit 1
fi
echo "PASS no development files in package"

# A reproducible omission is still a broken package. Require the documented licensing
# and provenance notices as nonempty, byte-identical archive entries.
for notice in LICENSE.txt THIRD-PARTY-NOTICES.txt UPSTREAM.txt; do
	entry="$(basename "$plugin")/$notice"
	if ! unzip -p "$work/first.zip" "$entry" > "$work/notice" \
		|| [ ! -s "$work/notice" ] || ! cmp -s "$plugin/$notice" "$work/notice"; then
		echo "FAIL package notice missing, empty or changed: $entry"
		exit 1
	fi
done
echo "PASS package includes all licensing and provenance notices"
