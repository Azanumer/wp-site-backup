# WP Site Backup

Full site backups as a single ZIP — a complete database dump (`database.sql`) plus `wp-content` — on demand or on a schedule, with automatic retention pruning. No external service, no `mysqldump` binary needed.

## What it does

- **One ZIP, everything** — database dumped table-by-table in 500-row chunks (low memory), plus all of `wp-content`, zipped with `ZipArchive`.
- **On demand** — Tools → Site Backups → "Create backup now".
- **Scheduled** — daily or weekly via WP-Cron (Settings → Site Backup), first run one hour after activation.
- **Retention** — keeps the newest N backups (default 7), older ones are pruned automatically after each run.
- **Download / delete** — every backup can be downloaded or deleted from the Tools page.
- **Protected storage** — backups live in `wp-content/wsb-backups/`, blocked from direct web access with `.htaccess` + `index.php`.
- **Skips the junk** — caches, `upgrade/`, `.git` and `node_modules` are excluded from the ZIP.

## Restoring

1. Unzip the backup, import `database.sql` into a fresh database (phpMyAdmin or `mysql < database.sql`).
2. Copy the `wp-content/` contents over the new install's `wp-content/`.
3. Update `wp-config.php` with the new database credentials (and the site URL if it changed).

## Requirements

- WordPress 5.8+
- PHP 7.4+ with the Zip extension (`ZipArchive`)

Very large sites may hit PHP time or memory limits during a backup — for those, use a server-level backup instead. Backups are made by the web server user, so the ZIP is owned by that user.

## Uninstall

Deletes the settings, run log and cron event. Existing backup ZIPs are kept — delete `wp-content/wsb-backups/` yourself if you no longer need them.

MIT licensed.
