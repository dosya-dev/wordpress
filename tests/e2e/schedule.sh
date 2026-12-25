# Sourced by bin/e2e (part of mode admin): when the next scheduled backup runs, on the real Action Scheduler of site-a.
# Uses bin/e2e's wpa and fail.

# "<number planned> <recurring|single> <weekday 1-7> <local time>" of the plan
plan() {
  wpa eval '$p = as_get_scheduled_actions(["hook" => "dosya_backup_scheduled", "group" => "dosya-backup", "status" => "pending", "per_page" => 10]);
    $s = $p ? reset($p)->get_schedule() : null;
    echo count($p), $s ? " " . ($s->is_recurring() ? "recurring" : "single") . " " . $s->get_date()->setTimezone(wp_timezone())->format("N H:i") : "";'
}
settings() { wpa eval "\\Dosya\\Backup\\Wp\\Scheduler::sync(\\Dosya\\Backup\\Wp\\Settings::save($1), true);"; }
plan_is() { [[ "$(plan)" == $1 ]] || fail "$2: planned is '$(plan)', expected '$1'"; }
# replaces the plan by one that is due since a minute
make_due() { wpa eval 'as_unschedule_all_actions("dosya_backup_scheduled", [], "dosya-backup"); as_schedule_single_action(time() - 60, "dosya_backup_scheduled", [], "dosya-backup");'; }
scheduled_jobs() { wpa eval 'echo count(array_filter(\Dosya\Backup\Wp\Plugin::jobs()->recent("backup", 50), function ($j) { return ($j["cursor"]["label"] ?? "") === ""; }));'; }

schedule() {
  local day before
  settings '["schedule" => "daily", "time" => "03:00"]'
  plan_is '1 single ? 03:00' "a daily plan"

  # the plan follows the site's time zone
  wpa option update timezone_string Asia/Tokyo >/dev/null
  plan_is '1 single ? 03:00' "after the time zone changed"
  wpa option update timezone_string America/New_York >/dev/null
  plan_is '1 single ? 03:00' "after the time zone changed again"

  # a weekly plan of an earlier version, moved away from its time: the first request after the update puts it right, on its day
  day=$(wpa eval 'echo wp_date("N", time() + 3 * DAY_IN_SECONDS);')
  wpa eval '$o = \Dosya\Backup\Wp\Settings::get(); $o["schedule"] = "weekly"; unset($o["weekday"]); \Dosya\Backup\Wp\Settings::write("dosya_backup_settings", $o);
    as_unschedule_all_actions("dosya_backup_scheduled", [], "dosya-backup");
    as_schedule_recurring_action((new DateTimeImmutable("+3 days", wp_timezone()))->setTime(8, 17)->getTimestamp(), WEEK_IN_SECONDS, "dosya_backup_scheduled", [], "dosya-backup");
    update_option("dosya_backup_db_version", "0.0.1", false);'
  # a key that a restore of an earlier version left on a table that is gone: no row goes in
  wpa eval 'global $wpdb; $p = $wpdb->prefix; $gone = \Dosya\Backup\Db\DbImporter::oldName($p . "e2e_parent");
    $wpdb->query("SET foreign_key_checks = 0");
    $wpdb->query("CREATE TABLE {$p}e2e_parent (id BIGINT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
    $wpdb->query("INSERT INTO {$p}e2e_parent VALUES (1)");
    $wpdb->query("CREATE TABLE {$p}e2e_child (id BIGINT NOT NULL, KEY id (id), CONSTRAINT e2e_key FOREIGN KEY (id) REFERENCES $gone (id)) ENGINE=InnoDB");'
  child() { wpa eval 'global $wpdb; $wpdb->hide_errors(); $wpdb->query("SET foreign_key_checks = 1"); echo (int) $wpdb->query("INSERT INTO {$wpdb->prefix}e2e_child VALUES (1)");'; }
  [ "$(child)" = "0" ] || fail "the broken key takes a row"
  wpa eval 'echo 1;' >/dev/null
  plan_is "1 single $day 03:00" "a weekly plan after an update"
  wpa action-scheduler run --hooks=dosya_backup_repair_keys >/dev/null || fail "run the repair of the keys"
  [ "$(child)" = "1" ] || fail "the update did not repair the key"
  wpa eval 'global $wpdb; $wpdb->query("DROP TABLE {$wpdb->prefix}e2e_child, {$wpdb->prefix}e2e_parent");'
  settings '["keep" => 4]'
  plan_is "1 single $day 03:00" "a weekly plan after saving something else"
  settings '["schedule" => "daily", "keep" => 3]'

  # a backup whose time has come: it starts once, and the next one is planned before
  before=$(scheduled_jobs)
  make_due
  settings '["keep" => 3]'
  wpa action-scheduler run --hooks=dosya_backup_scheduled >/dev/null || fail "run the due backup"
  [ "$(scheduled_jobs)" = "$((before + 1))" ] || fail "saving the settings lost a backup that was due"
  plan_is '1 single ? 03:00' "after a scheduled run"
  wpa eval '$j = \Dosya\Backup\Wp\Plugin::jobs()->active(); if ($j) { \Dosya\Backup\Wp\Plugin::cancel($j["id"]); }'
  make_due
  wpa action-scheduler run --hooks=dosya_backup_scheduled >/dev/null || fail "run the second due backup"
  [ "$(scheduled_jobs)" = "$((before + 1))" ] || fail "two scheduled backups within an hour"
  plan_is '1 single ? 03:00' "after a run that was left out"

  # a lost or doubled plan comes back with the daily look
  wpa eval 'as_unschedule_all_actions("dosya_backup_scheduled", [], "dosya-backup"); do_action("action_scheduler_ensure_recurring_actions");'
  plan_is '1 single ? 03:00' "a lost plan"
  wpa eval 'as_schedule_single_action(time() + 7200, "dosya_backup_scheduled", [], "dosya-backup"); do_action("action_scheduler_ensure_recurring_actions");'
  plan_is '1 single ? 03:00' "a doubled plan"

  settings '["schedule" => "off"]'
  plan_is '0' "switched off"
  wpa eval 'do_action("action_scheduler_ensure_recurring_actions");'
  plan_is '0' "still off after the daily look"
  settings '["schedule" => "daily"]'
  wpa option delete timezone_string >/dev/null
  echo "E2E schedule OK"
}
