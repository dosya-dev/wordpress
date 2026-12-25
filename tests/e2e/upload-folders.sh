#!/usr/bin/env bash
# Runs inside the site-a container: uploads backup folders to site-b through the Restore & migrate tab's own requests.
# usage: upload-folders.sh <folder>...    prints "<name of the folder>: <the server's answer>" for each
set -euo pipefail
B=http://site-b; J=/tmp/juf
curl -s -c $J -b $J -o /dev/null "$B/wp-login.php"
curl -s -c $J -b $J -o /dev/null -d "log=admin&pwd=admin-pass-123&wp-submit=Log+In&testcookie=1" "$B/wp-login.php"
N=$(curl -s -c $J -b $J "$B/wp-admin/admin.php?page=dosya-backup&tab=restore" | sed -n 's/.*"ajaxUrl":"[^"]*","nonce":"\([a-f0-9]*\)".*/\1/p' | head -1)
[ -n "$N" ] || { echo "no nonce on site-b" >&2; exit 1; }
send() { curl -s -c $J -b $J "$B/wp-admin/admin-ajax.php" -F "nonce=$N" "$@"; }
for dir in "$@"; do
  # the same folder chosen again goes on with the same upload, as on the page
  id=$(basename "$dir"); up=$(printf %s "$id" | md5sum | cut -c1-32); sent=0
  for f in "$dir"/manifest.json.gz "$dir"/volumes/*.dosya; do
    size=$(stat -c %s "$f"); off=0
    while [ "$off" -lt "$size" ]; do
      dd if="$f" of=/tmp/piece bs=262144 skip=$((off / 262144)) count=1 status=none
      off=$(send -F action=dosya_upload_chunk -F "upload_id=$up" -F "name=$(basename "$f")" -F "offset=$off" -F "total=$size" -F "chunk=@/tmp/piece" \
        | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["data"]["next"] ?? "x";')
      sent=$((sent + 1))
    done
  done
  echo "$id: $(send -F action=dosya_upload_finish -F "upload_id=$up") pieces=$sent"
done
