# ADR 002: Fixture ingest and editorial selection

## Context

The foundation can enqueue a run and stop before paid stages. Feed ingest still needed fixture-backed collection, hygiene, clustering, ranking and admin edits. Paid research, live search and publication remain unavailable.

## Decision

- In fixture mode, ingest reads labelled synthetic feeds from `resources/fixtures/feeds/` and does not call publisher hosts.
- Articles are gated by the edition cutoff, first-run or last-successful lookback, hard exclusions, and date checks.
- Selection stores story clusters, explainable scores and include/exclude/reorder edits.
- `last_reported_at` stays empty until a successful publication.
- Research, script, audio and publication stay blocked. No faux finished episode is created.

## Consequences

A review run can show real selection cards from fixture items. Those cards are inspectable test material, not news and not a published programme.
