# ADR 001: First slice boundaries

## Context

The holding page is live. The current `main` deploy publishes `site/` with `--delete`. The host probe did not find on-host FFmpeg. PHP on the plan is 8.2.37.

## Decision

- Keep `site/` and the current deploy workflow unchanged.
- Add the PHP app beside the holding page in the repository.
- Serve the future app at `/projects/MorningBriefing/` with `public/` as the only document root.
- Use fixture adapters when keys are absent.
- Do not publish a faux edition.
- Do not claim assembly works.
- Target PHP 8.3+ without changing the plan-wide version.

## Consequences

Merging this pull request updates the repository and, because `site/` is unchanged, should republish the same holding page. The PHP app is not deployed by that merge.
