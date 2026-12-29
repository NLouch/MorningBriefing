# ADR 012: Live research and script drafts

Parts of this decision are extended by [ADR 013](013-live-audio.md).

## Context

Provider setup is in place on staging, which stays on `ADAPTER_MODE=fixture`. After a live-feed run finishes selection, the owner wants to spend money on OpenAI research and a two-presenter script for review. Hostinger has no cron here, the dashboard worker runs for about 20 seconds inside a web request, and reasoning models can take minutes.

## Decision

- **Explicit confirmation.** Only a live-feed run waiting after selection can start a live draft. `/admin/runs/{id}/live-draft` shows the estimated and maximum cost. The confirmation is a CSRF-protected POST with a checkbox and an HMAC token that binds the run, the attempt round, the stories, models, prices and planned calls. One `live_drafts` row per run (`007_live_drafts.sql`) and a conditional update for retries make double submissions harmless. Confirmations, completions and failures are audited. Selection edits are locked once a draft is confirmed.
- **Gate.** `PaidCallGate::check()` and `reserve()` are unchanged. `reserveLiveDraft()` is a separate path for the research and script roles only. It requires a live-feed run, an active confirmed draft for that run and room under the confirmed maximum, and it applies every existing setup, price and budget check. `WorkerService`, the scheduler, Generate episode and deployment never call it.
- **Requests.** `OpenAiResponses` uses the Responses API with a `developer` message, strict `json_schema` structured output, `background: true`, `store: true`, `service_tier: default`, `max_output_tokens` and `reasoning.effort: low` for reasoning models. Temperature and sampling parameters are omitted. Credentials and model IDs come from `SetupService`.
- **Execution on shared hosting.** The run inspector and editorial studio poll `POST …/live-draft/advance` from `public/assets/app.js`. Each poll holds a database lease and makes at most one short OpenAI request: either creating a background response or retrieving a stored one. The call is recorded as `sending` before it is sent and the response ID is stored as soon as it arrives, so a closed page or a reload continues the same response.
- **Budget.** Each call is reserved from its own input size and output cap, plus 20% headroom, rather than the episode-sized estimate entered in setup. Completed responses are settled from their reported tokens. Clear rejections (4xx other than 408) and connections that were never made release the reservation. Timeouts, 5xx errors, crashes while sending and responses that cannot be collected count the full reservation as spent and are not retried.
- **Limits.** Up to 12 stories and 3 sources per story, researched 4 stories per call. Research output is capped at 16,000 tokens and the script at 32,000. A call gets one automatic retry only after an unbilled connection failure or rate limit. The owner can confirm up to three rounds per run, and completed research is reused.
- **Sources.** Research uses the stored headlines and short feed excerpts. Article pages are not fetched, in line with using clearly identified available evidence and respecting publisher terms. The pages say so.
- **Validation.** Source text is passed as a JSON data block marked untrusted, and email addresses and phone numbers are redacted. Claims must cite stored sources of their own story. Claims that are unsupported, excluded, contain links or use numbers absent from the sources are dropped. The script must cover the researched stories in order between an intro and an outro, use both presenters, cite only that story's stored claim IDs, reuse only supported numbers and stay within the maximum programme length. An unusable script fails the draft. The target duration comes from the format settings.
- **Stop before synthesis.** Results are stored in `research_packets`, `claims`, `claim_sources`, `scripts` (status `live_draft`) and `segments`. The run stays in `awaiting_approval` at the script stage. `SynthesiseService` and `PublishService` refuse live-feed runs.

## Consequences

Progress only moves while a live draft page is open, though a response already sent keeps running at OpenAI. Feeds carry short summaries, so drafts will often be shorter than the target duration. OpenAI keeps stored responses for retrieval. Factual checks catch unknown citations and unsupported digits but cannot prove that every paraphrase is faithful, so the draft still needs review. `OPENAI_MOCK_URL` points the client at a loopback mock only when `APP_ENV` is `local` or `test`.
