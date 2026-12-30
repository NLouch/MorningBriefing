# Remaining after this slice

This slice lets the owner change the newsroom username and password from `/admin/account`. The current password is required. Other sessions are signed out after a successful change.

Still required before release:

- Install the `bin/cron.php` cron job on Hostinger and check its heartbeat
- Watch the first automatic run on staging, held for review
- Configure SMTP and send a test email from staging
- Hostinger storage limits and outbound HTTPS checks to the chosen providers
- Production cutover from the holding page
- Check playback of a published episode in Apple Podcasts
- Wider Brave search after credentials, budget and setup
- Off-host encrypted backup destination and staging restore rehearsal
- Full A01–A18 acceptance evidence
