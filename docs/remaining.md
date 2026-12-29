# Remaining after this slice

This slice adds live-feed runs, which ingest and select real news from Nik’s own feeds and then stop for review. Fixture material and live-feed runs are never published.

Still required before release:

- Hostinger PHP 8.3 folder runtime, CLI, cron, database and outbound HTTPS checks with Nik’s login
- Staging database and `config/local.php` on the server; migrations and owner setup then run from the staging deploy
- Production cutover from the holding page, after staging login works
- Staging folder and database
- Setup wizard for credentials, voices, pricing and budget
- Scheduled live ingest and live research beyond the manual live-feed run
- Wider Brave search after credentials, budget and setup
- Live TTS, generated artwork and its compositor, and verified assembly
- Production packaging and validation of audio, artwork, chapters, transcript and the candidate feed
- Real CloudConvert or Transloadit test job
- Atomic publication, media range gateway for stored MP3s, Apple Podcasts playback check
- SMTP notifications
- Off-host encrypted backup destination and staging restore rehearsal
- Full A01–A18 acceptance evidence
