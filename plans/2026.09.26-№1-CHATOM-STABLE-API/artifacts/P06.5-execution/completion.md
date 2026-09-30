# P06.5 — Completion Notes

Broadcasting owns the nine realtime AfterCommit effects and uses public operation projections rather than domain-event listeners. Its send, mutation, viewer-scoped, and channel-bootstrap payloads retain the existing wire names, fields, channels, driver overrides, and event envelopes. Core retains the push-contract AfterCommit stage. Forum owns its rerank and search AfterCommit stages; the old listeners were limited to forum topics, so the replacement search stages use `forum_topic` channel-type filters. Webhook fanout already uses `SpaceTransactions::afterCommit` and remains outbox-driven. Outbox prune now accepts `settled`, `fanned`, and `dispatched` rows.

ADR-0005 timing was reviewed and repaired: Persist registers deferred typed projection factories, and Record publishes them only after every Project contribution. The new edit regression mutates a message in Project, verifies no early projection exists, then verifies AfterCommit sees the Project value.

- `composer check`: exit 0 after final cleanup; 747 passed, 4 skipped, 4598 assertions.
- `composer test:packages`: exit 0; all package suites and dependency gates pass.
- `composer test:golden`: exit 0; 84 passed, 1 skipped, 1330 assertions; no REST/events fixture diff.
- Targeted arch, realtime, viewer, and pipeline suite: 23 passed, 118 assertions. The listener fixture is detected at its exact line; no package source contains `Event::listen`, `Event::subscribe`, or `BroadcastDomainEvents`.
- Webhooks prune filter in the package harness: 1 passed, 5 assertions.
- `php scripts/generate-api-manifest.php --check`: exit 0, 3 tests passed.
- Consumer install rows `broadcasting`, `webhooks`, and `batteries`: green receipts in `tests/Consumer/receipts/`.

Independent reviewer found pre-Project projection materialization, then re-reviewed the Record-stage repair and regression: review: codex/gpt-6-astra GREEN.
