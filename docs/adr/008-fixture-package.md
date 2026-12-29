# ADR 008: Fixture packaging

## Context

A fixture run has one joined audio file and one labelled cover. The specification's packaging stage gathers the media, a transcript, chapters, links and episode metadata before validation. In fixture mode the aim is an inspectable test bundle without creating or publishing an episode.

## Decision

- In fixture mode, packaging writes a private JSON manifest (`fixture_package`) that references the joined audio, the cover and a plain-text transcript (`fixture_transcript`) by artifact id and checksum.
- The transcript repeats only the stored fixture script lines, under a header that labels it as test material.
- Each line and chapter is timed from the stored clip lengths and the gaps found in the joined audio. Chapters run from their first line to the start of the next chapter, or to the end of the audio.
- The bundle is marked as fixture and not publishable. The audio stays a WAV file of tones. No MP3 is encoded, and no candidate feed, source-link list or episode metadata is produced.
- The bundle is kept through `artifact_refs`. The `chapters` and `episodes` tables are not used, because they belong to an episode.
- Running the stage again reuses the stored bundle. A missing or altered input fails the stage with a named error.
- The manifest and transcript are served only to a signed-in newsroom user from `/admin/packages/<id>`, with private, no-store caching.
- Live packaging stays blocked. No paid call is made in this slice.
- After fixture packaging, the run stops at validate with its own blocked message. No episode is created.

## Consequences

The run inspector and editorial studio show the fixture package with its chapters and transcript. It is test material, and production packaging and validation remain to be built.
