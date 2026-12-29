# ADR 011: Provider, voice and budget setup

## Context

Paid research, writing and voices need credentials, chosen model IDs, two authorised voices, prices and spending limits before they can be switched on. The specification prefers protected server configuration for secrets and allows an encrypted store that uses a vetted AEAD library with a separate key.

## Decision

- A signed-in **Provider setup** flow at `/admin/setup` walks through credentials, models, voices, budget and pricing, and a review. The Providers, Voices, Costs and budgets, Health and Notifications pages show the same setup.
- Migration `005_provider_setup.sql` adds a `credentials` table. Values are encrypted with OpenSSL's AES-256-GCM AEAD (`key_version` 2), using a key derived with HKDF-SHA256, a random 96-bit nonce and the credential name as associated data. AES-256-GCM is written whenever OpenSSL is present, so the web and CLI builds agree even if only one of them has sodium. Older libsodium XChaCha20-Poly1305 values (`key_version` 1) stay readable where sodium is available. Migration `006_credential_nonce.sql` lets the nonce column hold either nonce length. A usable configured `credentials.encryption_key` in `config/local.php` or `CREDENTIAL_ENCRYPTION_KEY` of at least 32 characters, different from the app and backup keys, is used as given.
- Otherwise `bin/migrate.php` and the staging deploy's `bin/staging-setup.php` generate a random key once in the private `config/credentials.key` with mode 0600. The file is excluded from git and from the staging upload, and the web app only reads it. An existing key file is never replaced. If credentials exist and their key is missing, or the file is invalid, the CLI step fails clearly and creates no new key.
- A configured key that is too short, matches the app or backup key, or is an obvious placeholder is ignored. The CLI and the web app both use `config/credentials.key` instead, and `config/local.php` is left unchanged. Credentials already saved with a placeholder that still worked keep using that placeholder until they are removed. If saved credentials exist with an unusable configured key and no key file, or neither OpenSSL nor sodium is available, storage stays off and the CLI prints a warning. The deploy log names the reason without showing the key.
- Saved credentials can be replaced or removed and are never shown again. Audit events name only the credential. Backups leave out the `credentials` table, so credentials are re-entered after a restore.
- A credential in server configuration takes precedence over a saved one.
- Model IDs are free-text settings stored in `provider_profiles`, with a few suggestions. Voices are stored in `voices` and assigned to Presenters A and B, with an authorisation confirmation.
- Monthly and per-run limits are stored in `budgets`. Prices are entered in pounds per billing unit in `price_catalog` for a specific role and model, and each call estimate adds 20% headroom.
- `PaidCallGate::check()` is the single check for a paid call. It refuses unknown providers, fixture mode, fixture and live-feed runs, missing setup or prices, missing limits, and calls that would exceed a limit once settled and reserved spend are counted. `reserve()` repeats the check while locking the budget rows and records the reservation.
- Connection tests run only on a button press and use read-only endpoints for OpenAI, ElevenLabs and CloudConvert, or an SMTP sign-in that sends no mail. Brave Search and Transloadit have no test. ElevenLabs error codes map to fixed messages, and only a short sanitized code is shown for unknown ones. A key without `models_read` is checked through voices instead. A voice is marked failed only when ElevenLabs reports it missing or inaccessible. API keys other than the SMTP password have surrounding whitespace, invisible characters and quotes removed.
- No pipeline stage reads this setup or uses the gate yet. `AdapterFactory` is unchanged, so runs behave as before and publication stays blocked.

## Why AES-256-GCM

The specification asks for a vetted AEAD library with a separate protected key, a random nonce and versioned rotation. It does not require libsodium. The Hostinger staging PHP 8.3 build runs without sodium, and Composer's runtime platform check only enforces the PHP version, so requiring `ext-sodium` in `composer.json` did not catch that. OpenSSL's AES-256-GCM meets the specification's requirements on that build. Backups use the same approach in a versioned `MBBK2:` format, and older sodium backups can still be decrypted where sodium exists.

## Consequences

Switching on paid stages later means wiring those stages through `PaidCallGate::reserve()`, resolving credentials and models from `SetupService`, and settling or releasing reservations. Changing the credential key makes saved credentials unreadable until they are entered again.
