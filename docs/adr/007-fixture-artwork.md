# ADR 007: Fixture artwork

## Context

Fixture assembly joins the stored tones into one file. The next stage needs an inspectable cover image without an image-model call, a paid provider or a published episode. Image extensions on the shared Hostinger plan could not be confirmed, so the cover should not depend on GD or Imagick.

## Decision

- In fixture mode, artwork draws one square branded cover after fixture assembly.
- The cover follows the branded fallback shape from the specification: neutral shapes, the programme wordmark, the branding colours and the edition date. It carries a large "FIXTURE" and "TEST MATERIAL" label. No story text or news is drawn on it.
- Branding comes from the settings snapshot stored with the run. The drawing is deterministic for those inputs.
- The image is a 600×600 PNG written by plain PHP. It is a review thumbnail, not the 3000×3000 podcast cover the specification asks for later.
- The file stays in private storage as a `fixture_artwork` artifact linked to the run. Its storage path includes that kind, so identical bytes of another kind are never attached. Assembly now also keeps its own path when its bytes match a clip.
- Running the stage again reuses the stored cover.
- The image is served only to a signed-in newsroom user from `/admin/artwork/<id>`, with private, no-store caching.
- Live artwork stays blocked. No image-model or paid call is made in this slice.
- After fixture artwork, fixture packaging can follow. No episode is created.

## Consequences

The run inspector and editorial studio show the fixture cover beside the fixture assembly player. It is test material, not episode artwork, and the real artwork compositor remains to be built.
