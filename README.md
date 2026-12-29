<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Complete Backup

Encrypted backups of your whole Nextcloud to your own storage, with restore

App for Nextcloud by Nexthosting (nexthosting.net). Licence: AGPL-3.0-or-later.

All functions are free.

## Restoring on a new server

1. Install Nextcloud and this app, connect the storage and enter the recovery key or the password, all on the settings page of the app.
2. Choose a backup on that page and restore it. On the command line, `occ komplettsicherung:liste` shows the backups, `occ komplettsicherung:wiederherstellen <ID>` restores one.

The new server may use another type of database than the old one (MySQL/MariaDB, PostgreSQL or SQLite). If the new database cannot store a value exactly, the restore uses the closest possible value and names the table and column.

If data in the storage is missing or damaged, a new server does not know yet which backups are affected. The backup you choose is checked before anything is changed. `occ komplettsicherung:pruefen` checks all of them.

## If a restore was interrupted

The restore turns maintenance mode on and, at the end, off again, even if you turned it on yourself in the meantime. It cannot be started while maintenance mode is on, because Nextcloud does not load any apps then.

As long as nothing has been swapped, your Nextcloud is unchanged. Maintenance mode is turned off again by itself, usually within seconds.

If Nextcloud stays in maintenance mode or no longer starts, use the rescue script. It works without Nextcloud and must be run as the user of the web server, in the folder of Nextcloud:

```
sudo -u www-data php custom_apps/komplettsicherung/rettung.php --fortsetzen   # continue the restore
sudo -u www-data php custom_apps/komplettsicherung/rettung.php --zurueck      # bring back the previous Nextcloud
```

Depending on the installation, the app is in `apps` instead of `custom_apps`, and the user has another name. If you are not sure which command to use, take `--zurueck`. Both say what they did and what to do next.

## Development

```
npm ci && npm run build        # frontend
composer install               # PHP tools (psalm, php-cs-fixer, phpunit in vendor-bin/)
composer test:unit && composer psalm && composer cs:check
npm run lint && npm run typecheck && npm test
```

Support: support@nexthosting.net
