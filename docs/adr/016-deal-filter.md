# ADR 016: Deal and advert filter

## Context

Some feeds, including Neowin, mix genuine news with deals, discounts, sponsored posts and adverts. Those items are hard to describe with categories or keyword rules. Live-feed runs currently stop after selection and spend nothing until the owner confirms a later step. Classification has to happen after ingest and before selection, without paying twice and without silently keeping or dropping an item when the model fails.

## Decision

- **Setting.** `settings.deal_filter` is off by default and may name a model. A blank model uses the configured research model. Each source may follow that setting, always filter, or never filter (`sources.deal_filter`). The Sources page explains the option.
- **When it runs.** After live ingest, the select stage prepares a `deal_filters` row. If no candidate needs classification, the row is `skipped` or `done` and selection continues. Otherwise selection waits. A manual run shows a quote and spends only after a CSRF-protected confirmation with an HMAC token, the same pattern as live research. An automatic run may confirm and classify only while automatic production is enabled, through `PaidCallGate::reserveDealFilter()`, and only within the confirmed ceiling and the budget limits.
- **Classification.** Items are sent in batches of 20. The request uses the research role and price, strict JSON schema output, and an untrusted data block of headline and feed summary. The response must classify every requested id as `news` or `promo` with a short reason. Invalid output fails the filter.
- **Cache.** `article_filters` stores the result against the article and a hash of its headline and summary. A later run reuses that row and does not pay again. A changed headline or summary is classified again.
- **Failure.** A failed call marks the filter failed, records the error on the run, and does not select. No item is kept or dropped. The owner can review the cost and try again. Completed classifications stay cached.
- **Selection.** Promo items are left out of clustering and stored as selections that are not included, with the reason. They stay visible in the run inspector and editorial studio. The owner can include one before a live draft is confirmed. Hard exclusions still win.

## Consequences

Classification uses only the headline and feed summary, so a deal written like a news story can be kept and a news story written like an advert can be filtered. The owner can correct either case in the studio. The cost estimate uses the research price even when a different model name is set. Fixture runs do not use the filter. The holding page is unchanged.
