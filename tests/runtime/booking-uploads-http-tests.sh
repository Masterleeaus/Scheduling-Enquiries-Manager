#!/usr/bin/env bash
# Customer photo upload over real HTTP (issue #581). A real multipart POST reaches a CI-only must-use fixture that
# passes the uploaded file through TZSEM_Booking_Uploads::check() and ::stage(), so the move into the private folder
# runs through wp_handle_upload() with a file PHP received by HTTP upload (is_uploaded_file is true).
#   U1 a PNG sent by HTTP upload is accepted by the content check
#   U2 it is staged in the private folder through WordPress's upload handler, byte for byte
#   U3 no copy lands in the public uploads folder, and the PHP cleans its request temp file, not copied
#   U4 discarding removes the staged file
#   U5 a text file named .png is refused by the content check
# No live provider is called. Env: B (base URL), WP_ROOT (site folder).
# Exit 0: every check passed; 1: a check failed; 2: setup could not run.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
B="${B:-${TZSEM_RT_URL:-}}"
[ -n "$B" ] && [ -n "${WP_ROOT:-}" ] || { echo "FAIL booking-uploads-http -- set B and WP_ROOT"; exit 2; }
pass=0; fail=0
ok()  { echo "PASS $1 -- $2"; pass=$((pass+1)); }
bad() { echo "FAIL $1 -- $2"; fail=$((fail+1)); }

TOKEN="$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
MU="$WP_ROOT/wp-content/mu-plugins"
FIXTURE="$MU/tzsem-ci-upload-probe.php"
WORK="$(mktemp -d)"
cleanup() { rm -f "$FIXTURE"; rm -rf "$WORK"; }
trap cleanup EXIT
mkdir -p "$MU" || exit 2
[ -e "$FIXTURE" ] && { echo "FAIL booking-uploads-http -- fixture path already exists"; exit 2; }
sed -e "s/TZSEM_CI_PROBE_TOKEN/$TOKEN/" -e "s|TZSEM_CI_PRIVATE_ROOT|$WORK|" "$HERE/booking-uploads-http-fixture.php" > "$FIXTURE" || exit 2

# A 2x2 PNG and a text file with an image name.
printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEUlEQVR4nGP4z8AARGDiPwMAHfAD/aAzCYkAAAAASUVORK5CYII=' | base64 -d > "$WORK/kitchen.png" || exit 2
printf '<?php echo "not a photo";\n' > "$WORK/fake.png"
PNG_SHA="$(sha256sum "$WORK/kitchen.png" | cut -d' ' -f1)"
URL="$B/wp-admin/admin-post.php?action=tzsem_ci_upload_probe&probe=$TOKEN"

field() { php -r '$d=json_decode(stream_get_contents(STDIN),true); $v=is_array($d)&&array_key_exists($argv[1],$d)?$d[$argv[1]]:null; echo is_bool($v)?($v?"true":"false"):(string)$v;' "$1"; }

OUT="$(curl -s --max-time 60 -F "photo=@$WORK/kitchen.png;type=image/png" "$URL" || true)"
if [ "$(field ready <<< "$OUT")" != "true" ]; then echo "FAIL booking-uploads-http -- fixture not reached: $(head -c 200 <<< "$OUT")"; exit 2; fi
if [ "$(field php_upload <<< "$OUT")" = "true" ] && [ "$(field checked <<< "$OUT")" = "true" ]; then
  ok "U1 a PNG sent by HTTP upload is accepted by the content check" "is_uploaded_file true"
else
  bad "U1 a PNG sent by HTTP upload is accepted by the content check" "$OUT"
fi
if [ "$(field staged <<< "$OUT")" = "true" ] && [ "$(field in_private_folder <<< "$OUT")" = "true" ] &&
   [ "$(field sha256 <<< "$OUT")" = "$PNG_SHA" ] && [ "$(field ref_sha256 <<< "$OUT")" = "$PNG_SHA" ]; then
  ok "U2 the photo is staged in the private folder through the upload handler" "sha256 matches"
else
  bad "U2 the photo is staged in the private folder through the upload handler" "$OUT"
fi
if [ "$(field public_copies <<< "$OUT")" = "0" ] && [ "$(field temp_moved <<< "$OUT")" = "false" ]; then
  ok "U3 no copy lands in the public uploads folder and the PHP cleans its request temp file" "public copies 0"
else
  bad "U3 no copy lands in the public uploads folder and the PHP cleans its request temp file" "$OUT"
fi
if [ "$(field discarded <<< "$OUT")" = "true" ]; then
  ok "U4 discarding removes the staged photo" "gone"
else
  bad "U4 discarding removes the staged photo" "$OUT"
fi

if [ "$(field store_erased <<< "$OUT")" = "true" ] && [ "$(field fixture_options_cleared <<< "$OUT")" = "true" ]; then
  ok "U6 verified synthetic store erased before clearing its own directory and key options" "gone"
else
  bad "U6 verified synthetic store erased before clearing its own directory and key options" "$OUT"
fi

OUT2="$(curl -s --max-time 60 -F "photo=@$WORK/fake.png;type=image/png" "$URL" || true)"
if [ "$(field checked <<< "$OUT2")" = "false" ] && [ "$(field code <<< "$OUT2")" = "type" ]; then
  ok "U5 a text file named .png is refused by the content check" "code type"
else
  bad "U5 a text file named .png is refused by the content check" "$OUT2"
fi

echo "Summary (booking-uploads-http): $pass passed, $fail failed"
[ "$fail" -eq 0 ]
