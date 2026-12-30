# Changelog

## 0.1.0 – 2026-12-30

First release.

- Daily backups of the whole Nextcloud: files, database, apps and settings. Only changes are transferred, and an interrupted backup continues where it stopped.
- Everything is encrypted on your server before it is sent. Only your recovery key or your password opens a backup.
- Storage of your choice: S3, SFTP, WebDAV or another Nextcloud, Windows share (SMB), FTP or FTPS, or a folder on the server. Storage from Nexthosting connects without typing in access data.
- Browse a backup and restore single files, folders, whole users or the whole Nextcloud, also on a new server and to another type of database (MySQL/MariaDB, PostgreSQL, SQLite).
- A restore shows first what will happen, keeps the current state as a safety copy and can be undone. The rescue script `rettung.php` works even if Nextcloud no longer starts.
- Retention by days, weeks and months, and an option for storage that does not allow deleting.
- Regular checks read data back from the storage and restore files as a test. Damaged backups are marked and never replace an intact one.
- When the storage is full, expired backups and data that is no longer needed are removed first, then the backup is tried again.
- One server per storage folder: another server can read and restore there, and makes backups only after taking over the folder.
- `occ` commands to back up, list, check, restore, take over and remove.
