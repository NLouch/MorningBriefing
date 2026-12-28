# Remaining after this slice

This pull request lands the foundation, schema, auth, listener and admin shells, pipeline skeleton, adapters and tests that run without paid providers.

Still required before release:

- Hostinger PHP 8.3 folder runtime, CLI, cron, database and outbound HTTPS checks with Nik’s login
- PHP deploy path that publishes `public/` only and leaves the holding page until that path exists
- Staging folder and database
- Setup wizard for credentials, voices, pricing and budget
- Live feed ingest against Nik’s chosen sources
- Research, script, TTS, artwork compositor and verified assembly
- Real CloudConvert or Transloadit test job
- Atomic publication, media range gateway for stored MP3s, Apple Podcasts playback check
- SMTP notifications
- Off-host encrypted backup destination and staging restore rehearsal
- Full A01–A18 acceptance evidence
