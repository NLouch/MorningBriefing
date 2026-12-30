# ADR 014: Finished episodes, publication, weather and editable settings

## Context

Live-feed runs can now produce an unmastered review mix. The owner wants to turn that mix, including mixes already on staging, into a finished episode and publish it to the listener site and the private podcast feed. Staging stays in `ADAPTER_MODE=fixture`, there is no cron, and no on-host ffmpeg is assumed.

## Decision

### Finishing

- `FinishService` works only on a live-feed run in `awaiting_approval` with a completed review mix. `/admin/runs/{id}/finish` shows the cost. Confirmation is a CSRF-protected POST with a checkbox and an HMAC token covering the run, round, choices, prices, model and branding. State lives in `live_finishes` (`009_finished_episode.sql`). The page advances the work by polling `/finish/advance`.
- `PaidCallGate::reserveFinish()` allows only the `cloudconvert` and `image` roles for an active confirmed finish, within the confirmed maximum and the existing budgets.
- Mastering uses two CloudConvert jobs with fixed FFmpeg command tasks. The first measures loudness. The second applies two-pass `loudnorm` to −19 LUFS, limits peaks, encodes mono 44.1 kHz 96 kbps CBR and measures the output again with `ebur128` and `silencedetect`. The result is rejected if its format, length, loudness (±1.5 LU) or true peak (above −1 dBTP) is wrong. Credits reported by CloudConvert are settled, and finished jobs are deleted. Upload and download URLs must be HTTPS `cloudconvert.com` hosts.
- Unmastered audio is only used when the owner explicitly picks that option. It is labelled in the newsroom and recorded as a warning check.
- Cover art uses the configured OpenAI image model through `/v1/images/generations`. The request asks for an 816×816 medium-quality JPEG. 768×768 is below the models' 655,360-pixel minimum, and 816×816 is the smallest supported square at least 768 pixels. Quality defaults to `auto`, which can already choose a named level; the request sends `medium` so quality drops only a little. `EpisodeCover` composites the logo or wordmark, title and date with GD into a 3000×3000 JPEG plus 1200 and 600 pixel thumbnails, upscaling the source. If generation fails, a deterministic fallback cover is used. Without GD, generated art is unavailable and a plain PNG fallback is drawn. The font is shipped in `resources/fonts` because staging keeps `public/` outside the app root. The finishing estimate still uses the configured per-image price. See ADR 016.
- The package holds an ID3v2.4-tagged MP3 with embedded cover and chapters, Podcasting 2.0 chapters JSON, a text transcript, WebVTT captions and show notes with sources and disclosures. `EpisodeValidation` checks files, audio, loudness, artwork, chapters, tags, transcript, sources and a candidate feed.
- A retry keeps a finished master or generated image instead of paying again. Up to five rounds are allowed before publication.

### Publication

- `EpisodeService::publish()` is a separate owner action with confirmation and a reason. It re-runs validation and then inserts the episode, chapters and story snapshots in one transaction. Stories get a `reported` update and `last_reported_at`. Unpublishing needs confirmation and a reason and is audited. The run stays in `awaiting_approval`; the episode status is authoritative.
- Only live-feed runs without fixture material can be published. The worker's `PublishService` is unchanged and listener pages and the feed only show episodes created by this path.
- Media is served to signed-in listeners at `/episodes/{uuid}/media/{kind}` and to feed tokens at `/podcast/{token}/media/{uuid}/{kind}`, with byte ranges, HEAD, ETag and Last-Modified. `PodcastFeed` writes RSS 2.0 with Apple Podcasts fields and `itunes:block` so the private feed is not listed. Rotating or revoking the feed token needs confirmation.
- The listener pages show cover art, a player with chapter and speed controls, saved progress, searchable transcript, sources and story feedback.

### Weather

- Weather uses the Met Office Weather DataHub Global Spot hourly forecast (`/sitespecific/v0/point/hourly`, `apikey` header). The key is stored in the existing credential store, whose ciphertext column is widened for long keys.
- It is off by default and only used when enabled on `/admin/weather` with a key and a location. The forecast is fetched once before the script of a new live draft and passed in as a sourced item. The chapter sits before the sign-off. If the forecast fails, is stale or does not cover the edition date, the segment is skipped. No other provider is used.
- The free Global Spot plan (360 calls per day) is assumed and recorded as free with zero cost, so it does not reserve budget. Episodes carry “Powered by Met Office data”.

### Branding and settings

- Logo uploads accept PNG, JPEG or WebP up to 2 MB and 64–4000 pixels and are re-encoded as PNG with GD. The logo appears in both layouts and on covers. Branding colours are applied through `/brand/theme.css` to respect CSP.
- Format, branding, pronunciation, weather, topics and exclusions can be edited with validation, CSRF and audit.

## Consequences

- CloudConvert and OpenAI image generation have only been exercised against mocks and local FFmpeg. The first real finish on staging is the real check.
- Image generation is synchronous and can take a minute or two inside one polling request.
- Whether staging PHP has GD with FreeType could not be confirmed in advance. The Health page now reports it.
