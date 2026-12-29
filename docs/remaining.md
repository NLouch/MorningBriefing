# Remaining after this slice

This slice gathers fixture audio, a cover, a transcript and chapter timings into one labelled test package. Validation and publication stay blocked.

Still required before release:

- Hostinger PHP 8.3 folder runtime, CLI, cron, database and outbound HTTPS checks with Nik’s login
- Staging database and `config/local.php` on the server; migrations and owner setup then run from the staging deploy
- Production cutover from the holding page, after staging login works
- Staging folder and database
- Setup wizard for credentials, voices, pricing and budget
- Live feed ingest against Nik’s chosen sources
- Wider Brave search after credentials, budget and setup
- Live TTS, generated artwork and its compositor, and verified assembly
- Production packaging and validation of audio, artwork, chapters, transcript and the candidate feed
- Real CloudConvert or Transloadit test job
- Atomic publication, media range gateway for stored MP3s, Apple Podcasts playback check
- SMTP notifications
- Off-host encrypted backup destination and staging restore rehearsal
- Full A01–A18 acceptance evidence
