# Remaining after this slice

This slice adds provider, voice, pricing and budget setup and a paid-call gate. No paid pipeline stage is switched on, and publication stays blocked.

Still required before release:

- Hostinger CLI, cron, storage limits and outbound HTTPS checks to the chosen providers
- Install and monitor the recurring scheduler and worker cron on Hostinger
- Production cutover from the holding page
- Enter Nik’s real credentials, models, voices, prices and budgets, and run the connection tests
- Scheduled live ingest and live research through the paid-call gate, with settlement and release of reservations
- Wider Brave search after credentials, budget and setup
- Live TTS and voice previews, generated artwork and its compositor, and verified assembly
- Production packaging and validation of audio, artwork, chapters, transcript and the candidate feed
- Real CloudConvert or Transloadit test job
- Atomic publication, media range gateway for stored MP3s, Apple Podcasts playback check
- SMTP notifications
- Off-host encrypted backup destination and staging restore rehearsal
- Full A01–A18 acceptance evidence
