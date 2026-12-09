# Backup and restore

A database dump is not a complete backup. Back up the MySQL database, the private original and thumbnail bytes referenced by media records, and the application's essential secret/config references (especially `APP_KEY`) in approved private systems. Do not commit any of these to either GitHub repository.

## Capture a consistent backup

1. Pick an operator and an authorized maintenance window. Stop new writes and pause upload/cleanup workers or scheduled jobs until the snapshot is captured. Record the backend and frontend revisions, MySQL version, database name, private disk driver and time.
2. Export MySQL using a separately configured least-privileged client profile. For a dedicated InnoDB database:
   ```bash
   mysqldump --login-path=family-backup --single-transaction --no-tablespaces --set-gtid-purged=OFF family_tree > family-tree.sql
   ```
   Use the real database name, never a password on the command line. Confirm the exit status and retain the dump in encrypted backup storage with restricted access.
3. Copy all private media objects, preserving relative keys and metadata needed to restore the configured disk. For the local private disk, the default is Laravel's `storage/app/private` directory. Confirm actual configured paths or bucket prefixes and back up any configured private disk separately. Never use the public storage disk for these photos.
4. Record checksums of the database export and the file/object inventory. Re-open writes only when both copies have completed. Restore the app key from the operator's secret store rather than putting it in the archive or release log.

## Rehearse in isolation

Restore to a newly provisioned, empty database and an isolated private media disk with equivalent configuration. Restore the database and all object keys; point the app at the restored resources, not production. Keep outbound mail and workers that contact third parties off during the rehearsal. Check actual record counts, a known root and its links, login, a private photo and thumbnail for a permitted user, and rejection without a session. Check archive history and timeouts on any offsite download. Record the snapshot, results and recovery time. Do not call a backup usable until the data plus media restore has passed.
