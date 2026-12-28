# Backup

`php bin/backup.php` writes a local encrypted archive and manifest under `storage/`.

Admin can create the same local backup. That copy is not disaster recovery.

Off-host destination is deferred: https://github.com/NLouch/MorningBriefing/issues/3

Restore rehearsal belongs on staging, which is not created yet.
