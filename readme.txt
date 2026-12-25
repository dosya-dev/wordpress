=== dosya Backup ===
Contributors: dosyadev
Tags: backup, restore, migration, clone, database backup
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and move your site. Restoring is free at any size, with no account.

== Description ==

* Back up the whole site, only the database, or only files.
* Restore or move a site to a new address with no size limit and no paid add-on.
* Upload a backup in small pieces, so your host's upload limit never matters.
* A safety copy of the database is made before every restore, so you can undo it.
* Works on hosts with short time limits: every job runs in small resumable steps.
* WP-CLI: `wp dosya backup`, `wp dosya restore`, `wp dosya list`, `wp dosya verify`.

Sites whose wp-content folder lives outside the WordPress folder are not fully supported yet.

Source code, issues and pull requests: https://github.com/dosya-dev/wordpress

== External services ==

The plugin contacts no outside service until the site owner connects it to a dosya account. Without a connection, backups stay on your server until you download them.

When you choose "Connect to dosya", the plugin sends you to https://dosya.dev with the site address, the home address, the site name, a random site identifier (not derived from any personal data) and whether this is a multisite install. You approve the connection there once.

After that the plugin talks only to https://api.dosya.dev. Every request carries the plugin version and the WordPress version in its User-Agent. During backups it uploads the backup files you make, with their sizes and checksums, and registers the backup. When you disconnect, it tells dosya.

dosya privacy policy: https://dosya.dev/privacy
dosya terms of service: https://dosya.dev/terms

== Screenshots ==

1. The Backups tab: the status card, the backup list with where each copy is stored, and Back up now.
2. The restore dialog: what will be replaced, the safety copy, and the Restore site button.
3. The Schedule tab: automatic backups, retention, safety copy and email settings as plain sentences.
4. The dosya tab: connect the site to keep a second copy of every backup off this server.

== Changelog ==

= 0.3.3 =
* A restore brings back exact numbers, on/off (BIT) values, collations, MariaDB table options and views in any order. Foreign keys left broken by an earlier restore are repaired.
* Incremental backups can be uploaded and restored on a new site after a lost server. A missing or damaged earlier backup is named, and the upload is kept until it is there.
* Scheduled backups follow the site's own clock. A change to summer time, a late visitor or an update no longer moves them.
* The result names what a backup cannot hold: links to places outside the site, routines, events, and views that read another site's tables.
* Two starts at the same moment make one job, the screen no longer waits for ever on a step without an answer, and switching the plugin off ends the job.
* Old backups are removed before a new one is made, so nights without an upload do not fill the disk.
* When dosya refuses the site's key, the page says that the site was disconnected.
* While a restore runs, the sign-in page, the REST API and XML-RPC are closed as well, because the plugins that protect them are switched off. An administrator who is signed in stays signed in.

= 0.3.2 =
* A restore only creates, renames or drops tables and views under this site's own prefix. A backup from another install on a shared database can no longer touch that install's tables; the restore stops with an error instead.

= 0.3.1 =
* Text domain and folder follow the WordPress.org slug, dosya-backup-restore-migration.
* The restore guard is a file shipped with the plugin and copied into mu-plugins while a restore runs; nothing is generated.
* Every translatable string is a literal, so the translation tools can read all of them.
* On a site without a MySQL or MariaDB database the plugin activates quietly and explains on the Plugins screen why it stays idle.
* Action Scheduler 4.2.0; WordPress 6.9 or newer.

= 0.3.0 =
* The plugin is named dosya Backup, matching its WordPress.org slug and text domain.
* Ready for the WordPress.org directory: translation template, screenshots, and a clean Plugin Check run.
* The plugin link points at dosya.dev/integration/wordpress/.

= 0.2.0 =
* A redesigned admin page in four tabs: Backups, Restore & migrate, Schedule and dosya.
* A status card on the Backups tab says in one line whether the site is protected, and names the one fix when it is not.
* Back up now asks what to back up and takes an optional note, shown in the backup list.
* A restore dialog that says what will be replaced, makes a safety copy of the current site first, and offers Undo after the restore.
* Admin notices when the last backup failed or the dosya connection was lost, dismissible until the problem changes.
* Email when a backup fails or is skipped, and optionally when one completes.

= 0.1.0 =
* First release: local backups, restore and migration.
