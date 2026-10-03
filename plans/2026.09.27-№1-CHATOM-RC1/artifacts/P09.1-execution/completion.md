# P09.1 implementation and validation

Executor: codex/gpt-6.1-sol/xhigh. Durable run d1d20dbc2cbb7a69b030d62513f7606d37bf43a2d224790a707d20ebd6efc8c4. Provider-written route attested; bounded scope/scan correction D18 re-admitted with pre_mutation allow.

The boolean escape hatch is removed from runtime. Config-named EgressProfile values allow private IPs only within their CIDRs and optional exact host allowlist; a shared binary policy always denies cloud metadata, loopback/link-local, multicast and reserved addresses before profile allowances, including IPv4-mapped/compatible IPv6. Known NAT64/6to4 prefixes are denied entirely, including embedded public IPv4, following the actual Grok finding (D18). Both DNS resolutions and every redirect use the same checks and pinned HTTP addresses. Unknown profiles suppress with egress_profile_unknown; non-public profiles need trusted_global and a finite scope allowlist.

EndpointAudience assignment locks the current endpoint through the public SpaceTransactions port, checks the egress Gate ability unless called by the operator, bumps revision and records actor/from/to. Storage identity uses the registered ledger table and connection, independent of the subscription space field. The operator command is space-aware and audit actor is system:cli; rejected commands write nothing. Egress doctor reports unresolved/outside-CIDR/always-denied DNS answers without addresses in diagnostics. V1 is unchanged; V2 discards old grants and restores only false flags on rollback. Current-schema golden, config/API references, ownership metadata, webhooks guide and UPGRADING are updated.

## Verified checks

- PHP 8.4.1 composer check: exit 0, including Pint, PHPStan, Rector, generated artifacts and nested composer test (1065 passed, 37 environment-dependent skips, 5191 assertions). checks/translation-composer-check.log.
- PHP 8.4.1 composer test:api-manifest: exit 0; 3 passed, 23 assertions. checks/translation-api-manifest.log.
- Webhooks package install: COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q exit 0, with the pre-existing out-of-date-lock warning; no dependency versions changed.
- Final webhooks SQLite suite: exit 0; 174 passed, 2 PostgreSQL-only skips, 588 assertions. checks/translation-package.log.
- Disposable PostgreSQL 17 package suite before the final transaction-port/ledger delta: exit 0; 152 passed, 535 assertions. The changed scope reran on a fresh disposable PostgreSQL instance: 104 passed, 257 assertions, including the separate ledger and up/down proof. checks/webhooks-postgres.log and checks/translation-postgres.log.
- Generated PostgreSQL current-schema golden: 1 passed; immutable V1 DDL/dump preserved, three-driver V2 append proof added. checks/schema-golden.log and checks/integration-repair.log.
- Negative control: in an isolated PHP process, a byte copy of WebhookEgress without always-deny checks made 37 metadata/transition tests fail (exit 1). Runtime source was never modified by the control. checks/translation-negative-control.log.
- Legacy flag scan: only immutable V1, reversible V2 and migration proof references, zero runtime references. Exact clarified requirement is D18. checks/translation-legacy-flag-scan.log.
- Scoped final lint and plan lint: exit 0. checks/affected-lint-final.log and checks/plan-lint-before-close.log.

## Observed limits

An exploratory full PostgreSQL composer check run after generating the golden failed because migrate:fresh leaves a previously installed forum trigger function; repeated CREATE FUNCTION fails and causes cascading test failures. That failed check is retained, not claimed green. The canonical PHP84/SQLite full suite and fresh affected PostgreSQL suite are green. Frozen V1 golden SQL/dump files have not been rewritten.

## Independent review

Owner-selected Grok 4.7/high returned RED in session 01a102a5-7b3d-7ae2-9ea5-e9fe17233211 for known NAT64/6to4 embedded IPv4 bypasses. The regression set reproduced 23 failures before repair; the shared deny CIDRs now block the complete three standard prefixes. Final root, package, affected PostgreSQL and negative-control checks above cover the repaired code. Focused independent repair verification on Grok 4.7/high returned GREEN in session 01a102bd-a717-7f13-a51b-15e9fe93dcc1; no remaining defect in the repair. The actual verdict and review coverage are recorded in review.md and grok-review-round2.json. Actual round-1 verdict: review-round1.md and grok-review-round1.json.

Unrelated pre-existing plan/Claude changes and staged archive renames belong to the owner and are preserved. No push, tag or release is authorized by this invocation.
