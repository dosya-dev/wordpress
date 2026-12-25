# Sourced by bin/e2e (mode lost-server), after remote.sh: five nights of site-a go to dosya, the server is lost, and night
# five comes back on a new site from the uploaded folders alone. Uses remote.sh's fake_post, add_random_upload and rfail.

lost_server() {
  local verifier challenge code sdir n id out ids=() folders="" job
  DUMP=$(mktemp -t dosya-fake-dump.XXXXXX)
  export DUMP
  read -r verifier challenge < <(python3 -c "import base64, hashlib, secrets
v = secrets.token_urlsafe(48)
print(v, base64.urlsafe_b64encode(hashlib.sha256(v.encode()).digest()).decode().rstrip('='))")
  code=$(fake_post /fake/consent "{\"code_challenge\":\"$challenge\",\"state\":\"e2e-state\",\"site_url\":\"http://site-a\",\"name\":\"E2E\"}" | json 'd["code"]') || rfail "consent"
  wpa dosya connect --code="$code" --verifier="$verifier" >/dev/null || rfail "wp dosya connect"
  sdir=$(wpa eval 'echo \Dosya\Backup\Wp\Plugin::store()->dir();') || rfail "store dir"

  add_random_upload always.bin 3145728
  for n in 1 2 3 4 5; do
    add_random_upload "night$n.bin" 700000
    wpa post create --post_title="Night $n" --post_status=publish >/dev/null || rfail "post of night $n"
    wpa dosya backup >/dev/null || rfail "backup of night $n"
    id=$(wpa eval 'echo \Dosya\Backup\Wp\Plugin::remoteStore()->last()["backup_id"];') || rfail "id of night $n"
    ids+=("$id")
  done
  dump
  py "k = [d['backups'][i]['kind'] for i in '${ids[*]}'.split()]; assert k == ['full'] + ['incremental'] * 4, k" || rfail "the nights are not one full backup and four incremental ones"
  # what the owner downloads from dosya: the folders of the backups (the remote lane compares their bytes)
  "${dc[@]}" exec -T site-a sh -c "rm -rf /tmp/from-dosya && mkdir /tmp/from-dosya && for i in ${ids[*]}; do cp -r $sdir/\$i /tmp/from-dosya/ || exit 1; done" || rfail "copy the folders"
  out=$(tree_hash site-a)
  echo "ok 1 five nights in dosya: one full backup, four incremental ones"

  "${dc[@]}" cp tests/e2e/upload-folders.sh site-a:/tmp/upload-folders.sh
  up() { "${dc[@]}" exec -T site-a bash /tmp/upload-folders.sh "$@"; }
  # newest first: the answer names what is missing, and nothing is listed yet
  n=$(up "/tmp/from-dosya/${ids[4]}") || rfail "upload of night 5"
  grep -q '"code":"needs_earlier_backup"' <<<"$n" && grep -Eq 'builds on the earlier backup [0-9a-f]{32}\. Upload that one first' <<<"$n" || rfail "night 5 alone answered: $n"
  [ "$(wpb dosya list --format=json | json 'len(d)')" = "0" ] || rfail "night 5 is listed without its earlier backups"
  for n in 0 1 2 3; do folders="$folders /tmp/from-dosya/${ids[$n]}"; done
  # shellcheck disable=SC2086
  n=$(up $folders) || rfail "upload of nights 1 to 4"
  [ "$(grep -c '"success":true' <<<"$n")" = "4" ] || rfail "nights 1 to 4 answered: $n"
  n=$(up "/tmp/from-dosya/${ids[4]}") || rfail "second upload of night 5"
  grep -q "\"backup_id\":\"${ids[4]}\"" <<<"$n" || rfail "night 5 answered: $n"
  echo "ok 2 night 5 alone is refused with the name of the missing backup, then nights 1 to 4 and 5 are taken"

  # an own backup of the new site must not push the uploaded ones out before they are restored
  for n in 1 2 3 4; do wpb dosya backup --scope=db >/dev/null || rfail "own backup $n of site-b"; done
  out="$out
$(wpa post list --post_type=post --format=count)"
  job=$(wpb dosya restore "${ids[4]}" --async --yes) || rfail "start the restore"
  as_until_done wpb_limited "$job" || rfail "restore of night 5 on site-b"
  [ "$(tree_hash site-b)
$(wpb post list --post_type=post --format=count)" = "$out" ] || rfail "site-b does not have everything of night 5"
  [ "$("${dc[@]}" exec -T site-a curl -s -o /dev/null -w '%{http_code}' http://site-b/)" = "200" ] || rfail "site-b does not load"
  echo "ok 3 night 5 is back on the new site: every upload, every post"
  rm -f "$DUMP"
  echo "E2E lost-server OK"
}
