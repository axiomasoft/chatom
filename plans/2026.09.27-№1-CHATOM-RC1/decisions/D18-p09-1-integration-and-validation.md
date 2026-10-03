---
id: D18
date: 2026-10-03
status: accepted
item: P09.1
items: [P09.1]
supersedes: []
superseded_by: null
---

# D18 — P09.1 bounded integration and legacy-flag validation

**Actor:** codex/gpt-6.1-sol/xhigh, executing the owner-authorized P09.1 under the repository rule to preserve immutable V1 steps and repair affected integration checks.

## Solution

The original scan expected the old flag only in the new drop step, contradicting the required immutable V1 step and reversible V2 down(). Amend that validation explicitly: occurrences are permitted in immutable V1, V2 up/down and the migration test proving old grants are discarded; runtime create/update/delivery must contain none. No grant is retained or silently translated.

The existing database AuditRecorder strips from/to, so its allowlist now retains those profile transition fields, including null. Assignment uses the public SpaceTransactions port (NoRawSavepointTest), selects the owning registered space by endpoint table and connection, and locks a fresh endpoint. A separate-space operator test distinguishes storage identity from the subscription's space field. Core tables are written only through AuditRecorder.

Register the command's ownership in webhooks Composer metadata and update the affected root config, provider, health-check and migration inventories. Frozen V1 SQL/dump tests execute only V1 steps, preserving their existing snapshots; an added three-driver test verifies V2 is appended after that baseline, while the generated PostgreSQL current-schema golden includes V2. The core-only fixture tears down a space only when it created its schema. These are necessary integration repairs, with no dependency-version change or new unrelated API.

The item Files also explicitly names the shared EgressNetwork policy and generated config-schema/PHP API manifests and reference pages; these are the implementation and generated projections of the declared profile contract.

The actual Grok 4.7/high reviewer returned RED for IPv4 embedded through NAT64 and 6to4: PHP 8.4 classifies those answers as public, so metadata/private IPv4 could bypass the profile on a translating network. Regression tests reproduce 23 failures before repair. Add the three standard prefixes `64:ff9b::/96` (RFC 6052), `64:ff9b:1::/48` (RFC 8215), and `2002::/16` (RFC 3056) to the shared always-deny CIDRs. This intentionally denies entire prefixes, including translations to public IPv4; supporting translated egress is excluded. The same policy rejects overlapping config, both DNS resolutions, literals, redirect hops and doctor answers. Sources: https://www.rfc-editor.org/rfc/rfc6052, https://www.rfc-editor.org/rfc/rfc8215, https://www.rfc-editor.org/rfc/rfc3056. This is a bounded repair of the reported SSRF bypass, with no new API.

PHP84 denotes PHP 8.4.1 CLI as in prior P08 receipts. Full composer check runs on the canonical isolated SQLite harness. The affected package also runs on a fresh disposable PostgreSQL 17 instance. An exploratory full Postgres check after generating a schema golden failed because migrate:fresh leaves an existing forum trigger function; that unrelated harness limitation is recorded, not treated as green or repaired in P09.1.

## Why

Preserve the required immutable baseline and fail-closed upgrade while proving the new runtime path against existing ownership and transaction boundaries. Integration assertions and audit filtering must describe the delivered configuration and command rather than rejecting its registered extension points.
