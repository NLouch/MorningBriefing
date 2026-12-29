# Backup

`php bin/backup.php` writes a local encrypted archive and manifest under `storage/`.

Admin can create the same local backup. That copy is not disaster recovery.

Off-host destination is deferred: https://github.com/NLouch/MorningBriefing/issues/3

New backups are encrypted with OpenSSL AES-256-GCM and start with `MBBK2:`. Each backup is decrypted again after it is written to verify it. `BackupService::decrypt()` reads this format and older sodium backups where sodium is available.

Provider credentials saved in the newsroom and their key file `config/credentials.key` are left out of backups. Re-enter credentials after a restore. Copy the key file separately if you want to keep it.

Restore rehearsal belongs on staging and has not been done yet.
