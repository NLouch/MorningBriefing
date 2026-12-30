# Backup

`php bin/backup.php` writes a local encrypted archive and manifest under `storage/`. Admin can create the same backup from the newsroom.

This private app keeps encrypted backups on the Hostinger account only. That is enough for Nik's use; no separate off-host copy is planned.

New backups are encrypted with OpenSSL AES-256-GCM and start with `MBBK2:`. Each backup is decrypted again after it is written to verify it. `BackupService::decrypt()` reads this format and older sodium backups where sodium is available.

Provider credentials saved in the newsroom and their key file `config/credentials.key` are left out of backups. Re-enter credentials after a restore. Copy the key file separately if you want to keep it.
