# ADR 013: Longer live scripts and live review audio

## Context

The first real live draft worked on staging. The owner wants somewhat longer story segments and a way to hear a finished live draft as one playable audio file, including the draft already on staging. Hostinger still has no cron for this app, ffmpeg is not assumed to be available, and publication stays off.

## Decision

### Longer scripts

- New live drafts use the `live-research-v2` and `live-script-v2` prompts. Research may keep up to 7 claims per story instead of 5. The script prompt asks for story turns of two or three connected sentences, about 35 to 55 words, built only from the supplied claims. Each story gets a `suggested_words` guide that grows with the amount of evidence and stays within the programme target. The prompt forbids repetition, filler and invented background, and says to keep thin stories short. Claim and script validation are unchanged.
- Live ingest stores up to 1,200 characters of the feed's own description or content as `metadata_json.excerpt`. The 500-character summary used elsewhere is unchanged.
- Before each research call of a new draft, one polling step spends up to 12 seconds enriching that batch. Truncated feed summaries are re-read from their feed. If a story's first source is still short, `ArticleExcerpt` fetches a short excerpt of the article page through the same SSRF-guarded client used for feeds. It reads `robots.txt` first and skips the page when that file cannot be read or disallows this app or common AI crawlers. It also skips redirects to another host, pages marked `noai`, `noindex` or `nosnippet`, and pages marked as not free to read. Only up to 1,200 characters of paragraph text are kept, exclusions and redaction apply, and the source is labelled `article_excerpt`.
- The research reservation includes an allowance for the extra text, and the research output cap rises to 18,000 tokens. Existing drafts keep their stored text. A draft planned before this change is not enriched if it is retried.

### Confirmation and budget

- `LiveAudioService` works only on a live-feed run in `awaiting_approval` with a finished live draft. `/admin/runs/{id}/live-audio/sample` and `/admin/runs/{id}/live-audio/mix` show the cost. Confirmation is a CSRF-protected POST with a checkbox and an HMAC token covering the run, round, model, voices, price and lines. Confirmations, completions and failures are audited. State lives in `live_audio` and `live_audio_clips` (`008_live_audio.sql`).
- `PaidCallGate::reserveLiveAudio()` allows only the `tts` role, only for an active confirmed audio job on that live-feed run, and only within the confirmed maximum. The existing per-run limit counts everything the run has already spent, including research and scripting. The worker, scheduler, fixture runs and deployment never call it.
- Each line reserves its own character count plus 20% headroom at the saved price per character. The episode-sized estimate entered in setup is not charged per line. Successful calls settle from the `character-cost` header when ElevenLabs sends one, otherwise from the text length. 4xx rejections other than 408 and connections that were never made release the reservation. Timeouts, 5xx errors and crashes while sending count the reservation as spent and stop without retrying.

### ElevenLabs

- `eleven_v4` is documented for the Text to Dialogue API, so each line is sent to `POST /v1/text-to-dialogue` with one input, `model_id` and `language_code=en`. `eleven_v4_turbo` is documented for the Text to Dialogue WebSocket, so it uses `wss://api.elevenlabs.io/v1/text-to-dialogue/stream-input` with one registered voice and `close_socket`. Other models use `POST /v1/text-to-speech/{voice_id}`.
- Every request asks for `mp3_44100_96`, which matches the spec's output format and is available on every plan. 44.1 kHz PCM and WAV need the Pro plan. Voice settings are left at each voice's saved defaults. Enabled pronunciation rules are applied, and square brackets are replaced so script text cannot act as v4 audio tags.
- Failures are explained with `ElevenLabsError`, including exhausted credits, paid-plan restrictions, missing permissions and unusable voices or models.
- The voice sample reads the same short sentence with both presenter voices after its own cost confirmation.

### Execution

- `public/assets/app.js` polls `POST …/live-audio/{kind}/advance`. Each poll takes a database lease and voices up to three lines, stopping early after six seconds. Lines are marked `sending` before the request, and the clip, settlement and segment link are committed together. Reloading the page resumes from the stored state.
- Clips are keyed by a hash of the spoken text, voice, model and format. A finished clip with the same hash is reused and never paid for again. After a failure the owner can confirm a new round that pays only for the remaining lines. Unbilled connection failures and rate limits get one automatic retry.
- Each clip must be a complete MPEG-1 Layer III stream at 44.1 kHz with audio content. Clips are stored as validated private `live_clip` artifacts.

### Assembly

- The review file is joined in pure PHP. `Mp3::join()` concatenates the clips' MP3 frames in script order and inserts silent frames of the same bitrate and channel layout for the configured `segment_gap_seconds`. Because every clip has the same format, this needs no decoding, no ffmpeg and no second paid service, and it finishes inside one web request.
- The result is stored as a private `live_review_mix` artifact and labelled **Unmastered review mix · not published**. It has no loudness normalisation, music or mastering. CloudConvert or Transloadit remains the plan for production mastering.
- Segment start and end times and chapter offsets are calculated from the frame counts.

### Playback

- `/admin/live-audio/{id}.mp3` is behind the newsroom sign-in and serves only these two artifact kinds. `Response` supports single byte ranges, including open-ended and suffix ranges, and answers 416 for unsatisfiable ones, so seeking works in Safari on iPhone.
- The run inspector and editorial studio show the player near the top with duration, chapters that seek, audio spend and total run spend.
- `PublishService` still refuses live-feed runs. No episode is created, and Today, the archive and the feed are unchanged.

## Consequences

Audio progresses only while the page is open. A request with an unknown outcome may be counted as spent even if ElevenLabs did not bill it. Many publishers block AI crawlers in `robots.txt`, so some stories will still rely on feed text alone and stay short. The review mix is a listening copy and is not suitable for publication. `ELEVENLABS_MOCK_URL` points the client at a loopback mock only when `APP_ENV` is `local` or `test`.
