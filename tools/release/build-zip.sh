#!/usr/bin/env bash
# Usage: build-zip.sh <plugin-dir> <out.zip>
# Deterministic ZIP: sorted file order, fixed UTC mtimes (SOURCE_DATE_EPOCH), no extra attributes.
# Copies into a staging dir outside the repo first, so the source tree is never modified.
# Honours scripts/package-excludes.txt, so this and scripts/build-package.sh (which calls this
# script for its archive) give the same archive, byte for byte, for the same plugin files.
set -euo pipefail
# ZIP stores local DOS date/time fields even when file mtimes come from an epoch.
# Fix the archive timezone independently of the caller's host locale.
export TZ=UTC
src="$(realpath "${1:?plugin dir}")"; out="$(realpath -m "${2:?output zip}")"
epoch="${SOURCE_DATE_EPOCH:-1767225600}"   # 2026-01-01T00:00:00Z by default
name="$(basename "$src")"
excludes_file="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/scripts/package-excludes.txt"
exclude_args=()
if [ -f "$excludes_file" ]; then
    while IFS= read -r pattern; do
        case "$pattern" in ''|'#'*) continue ;; esac
        exclude_args+=(--exclude="$pattern")
    done < "$excludes_file"
fi
stage="$(mktemp -d)"; trap 'rm -rf "$stage"' EXIT
mkdir "$stage/$name"
tar -C "$src" "${exclude_args[@]}" -cf - . | tar -C "$stage/$name" -xf -
find "$stage/$name" -exec touch -h -d "@$epoch" {} +
rm -f "$out"
(cd "$stage" && LC_ALL=C find "$name" -print | LC_ALL=C sort | zip -X -D -q -@ "$out")
sha256sum "$out"
