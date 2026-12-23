#!/usr/bin/env bash
# Usage: measured-diff.sh [base-ref] [base-zip-path-in-ref]
# Measured diff from the v3.0.128 release ZIP (read from git history, as the upgrade test does) to the
# current plugin folder as packaged by tools/release/build-zip.sh. Prints file, line and entry-point counts.
# Defaults: base-ref 22dc106^, base ZIP titan-zero-trades-front-desk-3.0.128-r16.zip.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ref="${1:-22dc106^}"; zip_in_ref="${2:-titan-zero-trades-front-desk-3.0.128-r16.zip}"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
git -C "$root" show "$ref:$zip_in_ref" > "$work/base.zip"
bash "$root/tools/release/build-zip.sh" "$root/titan-zero-scheduling-enquiries-manager" "$work/cand.zip" >/dev/null
mkdir "$work/b" "$work/c"
unzip -q "$work/base.zip" -d "$work/b"; unzip -q "$work/cand.zip" -d "$work/c"
B="$(find "$work/b" -mindepth 1 -maxdepth 1 -type d | head -1)"; C="$(find "$work/c" -mindepth 1 -maxdepth 1 -type d | head -1)"
echo "base zip sha256 $(sha256sum "$work/base.zip" | cut -d' ' -f1) ($(basename "$B"))"
echo "candidate zip sha256 $(sha256sum "$work/cand.zip" | cut -d' ' -f1) ($(basename "$C"))"
echo "files: base $(find "$B" -type f | wc -l), candidate $(find "$C" -type f | wc -l)"
bash "$root/tools/release/manifest.sh" "$B" | sort > "$work/b.sha"; bash "$root/tools/release/manifest.sh" "$C" | sort > "$work/c.sha"
echo "unchanged (same path, same bytes): $(comm -12 "$work/b.sha" "$work/c.sha" | wc -l)"
echo "by git rename detection (-M50%):"
{ git diff --no-index -M50% --name-status "$B" "$C" || true; } | cut -c1 | sort | uniq -c | sed 's/ A$/ added/; s/ D$/ deleted/; s/ M$/ modified/; s/ R$/ renamed (with or without edits)/'
echo "lines: $( { git diff --no-index -M50% --shortstat "$B" "$C" || true; } | sed 's/^ *//')"
# Counts code matches only: lines that start with a comment marker (//, *, /*, #) are skipped.
count() { grep -rhE "$2" "$1" --include=*.php | grep -vE '^[[:space:]]*(//|\*|/\*|#)' | grep -oE "$2" | wc -l; }
for d in "$B" "$C"; do
  echo "$(basename "$d"): PHP files $(find "$d" -name '*.php' | wc -l), PHP lines $(find "$d" -name '*.php' -exec cat {} + | wc -l)," \
    "REST routes $(count "$d" 'register_rest_route\(')," \
    "admin-post hooks $(count "$d" "add_action\(\s*['\"]admin_post_[a-z_]")," \
    "logged-out hooks $(count "$d" "add_action\(\s*['\"](admin_post|wp_ajax)_nopriv_")," \
    "admin-ajax hooks $(count "$d" "add_action\(\s*['\"]wp_ajax_")," \
    "outbound HTTP call sites $(count "$d" 'wp_(safe_)?remote_(get|post|request)\(')"
done
