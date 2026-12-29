# ADR 009: Fixture validation

## Context

A fixture run has a labelled test package. The specification's validation stage checks audio, images, the feed, schema, duration, chapter bounds and sources before publication. Fixture output is a WAV of tones, a PNG cover and a test transcript, so only some of those checks apply.

## Decision

- In fixture mode, validation checks that the manifest is readable and marked fixture and not publishable for this run. It confirms that the audio, cover and transcript exist and match their checksums, that the WAV is readable and has the stated duration, that the PNG is valid, that the transcript repeats the stored script, that line and chapter timings are ordered and inside the audio, and that cited claims come from stored fixture sources.
- The results are stored as a private `fixture_validation` JSON report through `artifact_refs`. The report says these are test checks and that passing them does not make the package publishable.
- The production `validation_checks` table is not written, so fixture test results are never mistaken for release checks.
- Each run of the stage repeats the checks. An unchanged result reuses the same stored report.
- A failed check fails the stage with an error named after the first failed check, and the stored report still lists every result.
- Live validation stays blocked. No paid call is made in this slice.
- The publish stage refuses any run that is in fixture mode or carries fixture material. No episode is created and no notification is sent for fixture material.

## Consequences

The run inspector and editorial studio show a short validation summary with expandable details. A successful fixture run now stops at publish. Production validation, including MP3 quality, loudness and feed checks, remains to be built.
