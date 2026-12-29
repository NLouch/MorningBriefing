# ADR 006: Fixture assembly

## Context

Fixture synthesis stores a labelled tone for each script line. The next stage needs one inspectable file without a CloudConvert or Transloadit job, and without a published episode.

## Decision

- In fixture mode, assembly joins the stored clips in script order, with the configured gap between lines.
- The joined file stays in private storage and plays only for a signed-in newsroom user.
- Live CloudConvert and Transloadit assembly stays blocked. No paid job is started in this slice.
- After fixture assembly, fixture artwork can follow. No episode is created.

## Consequences

The editorial studio and run inspector can play the joined fixture file. It is test material, not a programme, and real assembly remains unverified.
