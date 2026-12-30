# ADR 015: Scheduled automatic runs, story memory and email notifications

## Context

The owner has published a first live episode by hand. The next step is to produce episodes on a schedule without a browser open. Staging stays in `ADAPTER_MODE=fixture`, Hostinger's default CLI PHP is 8.1, and shared hosting limits how long one process may run.

## Decision

### Scheduled runs

- `scheduled_runs` replaces the single daily schedule. Each entry has a name, weekdays or a one-off date, 1–168 hours back, start, cutoff and ready-by times in Europe/London, and an optional 3–40 minute episode length. Up to 20 entries are allowed. The old schedule is copied into the list once.
- `Recurrence` resolves each occurrence through `LondonSchedule`, so a time skipped in spring moves to the end of the gap and a repeated autumn time uses its first occurrence. Times are stored in UTC.
- Each occurrence is one `automatic_runs` row, unique by schedule and date and by slot (date and cutoff). Enabled entries on the same day may not overlap between start and ready-by. Only one automatic run is produced at a time.
- Pause stops new runs only. Blackout dates skip whole days. An occurrence that was due before automation was enabled, resumed or the entry was edited is not started afterwards.

### Cron worker

- `bin/cron.php` is a separate entry point, so installing cron never creates the old daily fixture runs. It uses `/opt/alt/php83/usr/bin/php` on Hostinger. A database lock stops ticks overlapping. A tick works for about 90 seconds and does not start a step that could run past 300 seconds. Each tick records a heartbeat shown on the dashboard, schedule and health pages.
- `AutomationService` creates a live-feed run in `automatic` mode and drives the existing `WorkerService`, `LiveDraftService`, `LiveAudioService` and `FinishService`. Their leases, idempotency and `PaidCallGate` reservations apply unchanged. The worker confirms only the first round of each service, so finished or failed work is never paid for again automatically.
- Automation is off until the owner confirms the per-run and monthly limits on `/admin/schedule/enable`. If a limit is later raised, new runs wait for a new confirmation.
- Finished episodes are held for review by default or published automatically. A late episode is held or published with a late label according to the late policy. Publication still goes through `EpisodeService::publish()`, which refuses fixture material.
- A run with no new or updated stories ends as a quiet day. Cancelling a run blocks further paid calls and publication.
- While automation is on, the tick collects enabled live feeds every 30 minutes without paid calls. `CandidateSampler` spreads candidates across six-hour slices and sources, with 150 candidates plus 50 per extra day up to 300.

### Story memory

- `StoryMemory` compares live candidates with stories published in the last 14 days and stories held for review by other scheduled runs. It uses shared articles, weighted word similarity, named entities, topics and time.
- Unchanged stories are skipped. A development with fresh reporting is an update. The script receives short recap claims from the earlier coverage and is told to recap briefly and then cover what changed.
- Weekly-review recaps are not included.

### Notifications and CloudConvert

- `NotificationService` queues one email per run and outcome (ready, held for review, failed, budget stopped). Emails are sent after production over TLS SMTP on port 465 or 587, and mail failures are only logged. `/admin/notifications` has a test email button.
- CloudConvert errors show CloudConvert's own code and message after keys, tokens, links, email addresses and long opaque strings are removed.

## Consequences

- Automatic production has been exercised against mocked providers only.
- The cron job must be installed by hand in hPanel.
- Turning automation off freezes a run in progress until it is turned on again or the run is cancelled.
- Story matching is lexical. Two reports of one event with very different wording can both be covered.
