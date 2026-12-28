# ADR 004: Fixture script

## Context

Research can store fixture claims. The next stage needs an inspectable script without paid calls, invented facts, or a published episode.

## Decision

- In fixture mode, the script stage writes one draft from the stored claims for that run.
- Each story line cites a stored claim key. A script that cites any other claim fails validation.
- Spoken text does not read web addresses aloud.
- The draft is labelled synthetic fixture material.
- Live script stays blocked. No OpenAI call is made in this slice.
- After the script, the run stops at audio synthesis. No episode is created.

## Consequences

The editorial studio and run inspector can show the fixture script. It is test material, not a programme, and cannot be published.
