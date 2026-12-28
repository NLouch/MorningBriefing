# ADR 005: Fixture synthesis

## Context

A fixture script can be stored. The next stage needs inspectable audio without a paid text-to-speech call, assigned voices, or a published episode.

## Decision

- In fixture mode, synthesis writes one short labelled WAV tone for each stored script line.
- Presenter A and Presenter B use different tones so the clips can be told apart. The tones are not speech.
- Clips stay in private storage and are served only to a signed-in newsroom user.
- Live ElevenLabs synthesis stays blocked. No paid call is made in this slice.
- After synthesis, fixture assembly can follow. No episode is created.

## Consequences

The editorial studio and run inspector can play the fixture clips. They are test material, not a programme, and cannot be published.
