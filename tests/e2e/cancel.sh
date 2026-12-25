# Sourced by bin/e2e (mode cancel): a restore on site-a that is stopped half way. Until then the backup's own PHP files
# wait in wp-content, which the web server serves. Uses bin/e2e's dc, wpa, json, fail and step_until_done.

CONTENT=/var/www/html/wp-content
STAGING=$CONTENT/dosya-restore-staging
in_a() { "${dc[@]}" exec -T site-a sh -c "$1"; }

# Starts a restore of backup $1 and steps it until it is in state $2; prints the job id.
restore_until() {
  local job state=""
  job=$(wpa dosya restore "$1" --async --yes)
  for _ in $(seq 1 100); do
    state=$(wpa dosya step "$job" | json 'd["state"]')
    [ "$state" != "$2" ] || { echo "$job"; return 0; }
    case "$state" in done|failed|skipped|cancelled) break ;; esac
  done
  wpa dosya status "$job" >&2
  return 1
}

# While the guard is up the plugins that protect the sign-in are off, so nobody new may get in by any door.
code_of() { in_a "curl -s -o /dev/null -w '%{http_code}' $1"; }
closed_doors() {
  local door
  # a dashboard request also moves the queue on, and this restore has to wait where it is
  in_a "echo '<?php add_filter(\"action_scheduler_allow_async_request_runner\", \"__return_false\", 99);' > $CONTENT/mu-plugins/e2e-no-async.php"
  for door in http://site-a/ http://site-a/wp-login.php "'http://site-a/?rest_route=/wp/v2/users'" http://site-a/xmlrpc.php \
    http://site-a/wp-admin/ "'http://site-a/wp-admin/admin-ajax.php?action=heartbeat'" \
    "-c /tmp/late -b wordpress_test_cookie=1 -d 'log=admin&pwd=admin-pass-123&testcookie=1' http://site-a/wp-login.php"; do
    [ "$(code_of "$door")" = "503" ] || fail "$1: a stranger gets $(code_of "$door") from $door"
  done
  in_a "! grep -q wordpress_logged_in /tmp/late" || fail "$1: a new sign-in worked"
  [ "$(code_of "-b /tmp/early http://site-a/wp-admin/")" = "200" ] || fail "$1: the signed-in administrator is locked out"
  in_a "rm $CONTENT/mu-plugins/e2e-no-async.php"
}

nothing_left() {
  local left
  left=$(in_a "ls -A $STAGING | grep -vx -e index.php -e .htaccess -e web.config || true")
  [ -z "$left" ] || fail "$1: staged files are left: $left"
  left=$(wpa eval 'echo implode(" ", preg_grep("/^dosya_t_/", $GLOBALS["wpdb"]->get_col("SHOW TABLES")));')
  [ -z "$left" ] || fail "$1: staged tables are left: $left"
  in_a "test ! -e $CONTENT/dosya-restore.lock && test ! -e $CONTENT/mu-plugins/dosya-restore-guard.php" || fail "$1: the guard is left"
}

cancel() {
  local id job file out
  # its source never holds the whole sentence, only what it prints does
  in_a "mkdir -p $CONTENT/uploads && echo '<?php echo \"STAGED MARKER\", \" RAN\";' > $CONTENT/uploads/marker.php && chown -R www-data:www-data $CONTENT/uploads"
  wpa dosya backup >/dev/null
  id=$(wpa dosya list --format=json | json 'd[0]["id"]')
  in_a "rm $CONTENT/uploads/marker.php"

  in_a "curl -s -o /dev/null -c /tmp/early -b wordpress_test_cookie=1 -d 'log=admin&pwd=admin-pass-123&testcookie=1' http://site-a/wp-login.php"
  job=$(restore_until "$id" db_transform) || fail "the restore did not get to its tables"
  closed_doors "a running restore"
  file=$(in_a "cd $STAGING && grep -rl 'STAGED MARKER' . | grep -v plugins/ | head -1 | cut -c3-")
  [ -n "$file" ] || fail "the marker is not staged"
  out=$(in_a "curl -s -o /tmp/staged.txt -w '%{http_code}' http://site-a/wp-content/dosya-restore-staging/$file; echo; head -c 200 /tmp/staged.txt")
  [ "$(head -1 <<<"$out")" = "403" ] || fail "a staged file is served, $file answers: $out"
  # and on a server that does not read .htaccess it is text, not a script
  out=$(in_a "mv $STAGING/.htaccess /tmp/ && curl -s http://site-a/wp-content/dosya-restore-staging/$file; mv /tmp/.htaccess $STAGING/")
  ! grep -q 'STAGED MARKER RAN' <<<"$out" || fail "a staged file runs as a script ($file)"
  wpa dosya cancel "$job" | grep -q 'Cancelled' || fail "wp dosya cancel"
  [ "$(wpa dosya status "$job" | json 'd["state"]')" = "cancelled" ] || fail "the job is not cancelled"
  nothing_left "wp dosya cancel"
  in_a "test ! -e $CONTENT/uploads/marker.php" || fail "the cancelled restore changed the site"
  [ "$(in_a "curl -s -o /dev/null -w '%{http_code}' http://site-a/")" = "200" ] || fail "site-a does not load after the cancel"
  [ "$(code_of http://site-a/wp-login.php)" = "200" ] || fail "the sign-in page is still closed after the cancel"

  # the same through the page's own endpoint
  job=$(restore_until "$id" db_transform) || fail "the second restore did not get to its tables"
  out=$(wpa eval "wp_set_current_user(1); \$_SERVER['REQUEST_METHOD'] = 'POST'; \$_POST['job_id'] = '$job';
    \$_REQUEST = ['action' => 'dosya_cancel', 'nonce' => wp_create_nonce('dosya_backup_admin')]; \\Dosya\\Backup\\Wp\\Admin\\Ajax::handle();")
  grep -q '"cancelled":true' <<<"$out" || fail "the cancel request answered: $out"
  nothing_left "the cancel request"

  # an earlier version only marked the job. After an update the first request queues a step for it, which clears up.
  job=$(restore_until "$id" db_transform) || fail "the third restore did not get to its tables"
  wpa eval "\\Dosya\\Backup\\Wp\\Plugin::jobs()->cancel('$job');"
  wpa eval '$GLOBALS["wpdb"]->query("DELETE FROM {$GLOBALS["wpdb"]->prefix}actionscheduler_actions");'
  wpa option update dosya_backup_db_version 0.0.1 >/dev/null
  wpa option get home >/dev/null
  wpa action-scheduler run --hooks=dosya_backup_step >/dev/null
  nothing_left "the update"

  # switching the plugin off ends the job, so that switching it on again weeks later does not bring the old site back
  job=$(restore_until "$id" db_transform) || fail "the restore before the switch-off did not get to its tables"
  wpa plugin deactivate dosya-backup-restore-migration >/dev/null
  wpa plugin activate dosya-backup-restore-migration >/dev/null
  [ "$(wpa dosya status "$job" | json 'd["state"]')" = "cancelled" ] || fail "the job is still there after the plugin was switched off and on"
  nothing_left "switching the plugin off"

  # once the site is being replaced the restore can only finish
  job=$(restore_until "$id" files_move) || fail "the fourth restore did not get to its files"
  if out=$(wpa dosya cancel "$job" 2>&1); then fail "cancelled while the site is being replaced: $out"; fi
  grep -q 'half restored' <<<"$out" || fail "the refusal says: $out"
  [ "$(code_of http://site-a/wp-cron.php)" = "200" ] || fail "the scheduler is locked out of a running restore"
  step_until_done wpa "$job" || fail "the restore did not finish after the refused cancel"
  [ "$(in_a "curl -s http://site-a/wp-content/uploads/marker.php")" = "STAGED MARKER RAN" ] || fail "the marker did not come back"
  nothing_left "the finished restore"
  echo "E2E cancel OK ($id)"
}
