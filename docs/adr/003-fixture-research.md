# ADR 003: Fixture research packets

## Context

Selection can stop a run at research. The next stage needs inspectable claims without paid calls, invented links, or a published episode.

## Decision

- In fixture mode, research builds one packet per included story from the stored article URLs, titles and excerpts only.
- Each claim is tied to a supplied source URL. A packet that cites any other URL fails validation.
- Source text is stored as data. Instructions inside that text are not followed.
- Packets and claims are labelled synthetic fixture material.
- Live research stays blocked. No OpenAI call is made in this slice.
- After research, the run stops at script. Publication stays disabled.

## Consequences

The editorial studio and run inspector can show fixture claims. Those claims are test material, not news, and cannot become a published programme.
