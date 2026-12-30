# ADR 016: Smaller cover-art requests at medium quality

## Context

Finished episodes ask OpenAI for one cover illustration, then composite branding onto a 3000×3000 JPEG. The live request used `1024x1024` and, on the finishing path, `medium` quality. The owner asked to reduce cover-art cost, then to drop quality only a little.

Current OpenAI Image API documentation for `gpt-image-2.6-flare` and `gpt-image-2.6-sunburst` (the suggested image models) says:

- Size defaults to `auto`. Recommended sizes include `1024x1024`. Custom `WIDTHxHEIGHT` sizes are allowed when both edges are multiples of 16, the aspect ratio is between 1:3 and 3:1, neither edge exceeds 3840, and the total pixel count is between 655,360 and 8,294,400.
- Quality defaults to `auto`. Explicit values are `low`, `medium`, `high`, `xhigh` and `max`. The docs do not say which named quality `auto` chooses. Automatic quality can already pick a level, including a higher one.

`768x768` is a square whose edges are multiples of 16, but it is only 589,824 pixels, so it is below the documented minimum. The smallest supported square at least 768 pixels is `816x816` (665,856 pixels). 816 is a multiple of 16.

## Decision

- Cover-art requests send `size` `816x816` and `quality` `medium`. Medium keeps a modest explicit quality because `auto` can already choose a level, and the owner asked not to drop quality far.
- The same size and quality are used by the finishing adapter (`OpenAiResponses`) and by the older live image adapter (`OpenAiAdapter`).
- The finishing plan stores the size and quality. The cost estimate still uses the configured per-image price; it does not recompute OpenAI token charges.
- The finishing screen states the request size and quality and that a smaller drawing should cost less.
- The compositor still draws a 3000×3000 cover plus 1200 and 600 pixel thumbnails. Validation still requires a square cover between 1400 and 3000 pixels, so the 816-pixel source is upscaled. The branded fallback is unchanged.

## Consequences

- A generated cover is softer after upscaling than a 1024-pixel source. Validation still passes if the composed files meet the existing size and decode checks.
- OpenAI output-token cost should fall versus a 1024×1024 medium request because the canvas is smaller. The app's budget reservation stays the owner-entered per-image price until that price is updated.
- Real OpenAI generations of `816x816` medium-quality covers have not been billed from this change; local checks use mocks and GD compositing.
