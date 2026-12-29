# ADR 010: Live-feed runs

## Context

Staging runs with `ADAPTER_MODE=fixture` so that no paid provider can be called. Nik wants to try real RSS and Atom feeds there and see real stories through ingest and selection. Switching the whole app to live mode would expose every provider adapter at once.

## Decision

- A live-feed run is started by hand from the dashboard, the Runs page or the Sources page. Scheduled runs and **Generate episode** keep using the configured adapter mode, so staging stays fixture by default.
- Each run stores its kind in the new `runs.feed_mode` column when it is queued: `fixture`, `standard` or `live_feeds`. Live-feed runs get their own `live_feeds` edition and never take the day's standard edition.
- A live-feed run executes only plan, ingest, discover and select. Discover is a no-op, so no search provider is called. After selection the run waits in `awaiting_approval` for review. Any other stage queued on such a run is refused with `live_feeds_selection_only`, and the publish service also refuses live-feed runs. No episode is created.
- Live-feed ingest reads only enabled sources whose host is outside the reserved `.test` domain. Fixture ingest reads only `.test` sources. Selection keeps the two apart: fixture runs see only fixture articles, and live-feed runs see only real articles from enabled sources. Live stories get their own fingerprint namespace.
- Live dates are judged against the real clock. When a live-feed run is started before the day's cutoff, that run's cutoff is the time it was queued. After the cutoff it uses the scheduled cutoff. The stored cutoff is shared by ingest and selection, and the lookback rules are unchanged. The fixture-only early-cutoff handling is not used.
- Live-feed runs fetch every feed in full without conditional requests, so each run reports what the feed currently holds. Articles stored by an earlier run count as seen before and remain eligible inside the window.
- Topics mapped to a source on the Sources page add that topic to the source's stories during live-feed selection when the topic is enabled. Clustering, scoring, hard exclusions and spoiler rules are otherwise unchanged.
- Feed fetching validates every redirect hop, follows at most three redirects, drops request headers on a cross-host redirect and pins the connection to a validated address. Responses are capped at 1.5 MB while streaming. XML with a DTD is rejected, and only RSS, Atom and RDF roots are accepted.
- Each feed gets up to 5 seconds and all feeds of a run share 12 seconds, inside the dashboard's 20-second pass. A worker with too little time left leaves a live-feed ingest for its next pass. The first 60 items per feed and the newest 150 candidate articles are used.
- A failing feed is recorded and the run continues. If every feed fails, or no real feed is enabled, the run stops with a clear reason.
- Previewing a real feed address fetches that feed, also in fixture mode. Nothing is stored by a preview. No sources are seeded.

## Consequences

Live stories can be inspected with links to the original articles on both the editorial studio and the run inspector, which also list each feed's result. DNS resolution before a fetch relies on the host resolver's own timeout. Live research, scripting, audio and publication remain unavailable for live-feed runs.
