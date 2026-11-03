---
title: "ADR-0011: Core conformance contract"
description: The revised boundary criterion, the answers to the audit questions Q1-Q57, the bounded non-goals, the compatibility ledger and the three conformance levels.
outline: [2, 3]
---

# ADR-0011: Core conformance contract

## Status

Accepted, 2026-10-24. Completes [ADR-0006](/architecture/adr/0006-package-boundary-1-0) and [ADR-0005](/architecture/adr/0005-operation-facts-at-package-seams); it does not supersede either.

## Context

The original audit is a historical input available in Git before its removal in
`47fa12e3`. Current T55/T56 sources are this adopted contract, including the
conformance levels and selected boundary rules below. The registry retains the
historical audit name and line references without requiring its deleted workspace copy.

The 2026-10-19 architecture audit lists 56 recommendation families (T01-T56), 25 architecture gates (A1-A25) and 57 questions (Q1-Q57). The extraction that followed moved the feature packages out of core and checked a narrower definition of done than the audit's. Several recommendations were adapted, some were not carried into any executable scope, and no document tied every obligation to code and a test. This record fixes the contract the registry `tests/Fixtures/Architecture/invariants.json` checks: every obligation has a selected contract, a current source, an implementation owner, an exact positive and negative proof, and a disposition. The audit is a direction, not a literal specification: its class and directory names are examples.

## Decision

### Identity

The vendor stays `axiomasoft`, the npm scope `@axiomasoft`, the GitHub organisation `axiomasoft` and the PHP namespace `Chatom`. There is no rename, no replacement package and no transition package. Persisted identities, schema IDs, operation IDs, routes and wire keys are not renamed.

### Boundary criterion

[ADR-0006](/architecture/adr/0006-package-boundary-1-0) keeps its criterion: a feature is a package when core stays meaningful without it (A) and it owns durable artifacts (B1), needs a dependency core does not require (B2) or has its own security surface (B3). It stays in core when it is necessary to the correctness or safety of every write (K1), is shared vocabulary or SPI of two packages (K2) or is a core port or dependency-free driver (K3).

The target product is a small protocol kernel plus a coherent base chat domain in one core, with independent feature packages over the public API and SPI. This is not a promise of a kernel-only distribution. Actors, Channels, Members, Messages, Documents and ReadState are the base model. This clarification replaces the ambiguity between A+B and K for the base chat domain in ADR-0006. REST and Agents stay in core; both are owner answers kept as given.

### Core chat domain

Reactions, Pins and Mentions stay in core as built-in chat modules, each for the same reason: they share the message lifecycle and the access check, add no dependency and no separate security surface, and a package boundary would duplicate both without a gain. Their tables and events count in the measured core budget (`tests/Arch/CoreBudgetTest.php`). An option to disable a module does not make it a separate Composer package.

### Drivers

Independent drivers without a dependency, artifact or security surface stay in core (K3). A new driver that needs a dependency, ships an artifact or has its own security surface is a separate package. Existing built-in drivers are not extracted.

### Repository layout

The monorepo tree with a root coordinator (`split.json`, the workspace manifests) is the layout. The audit's folder names are illustrations; ownership and layering are enforced by gates, not by copying names. Internal assembly helpers redistribute existing provider and plugin responsibilities; the public facade and IDs stay, and the old graph is compared with the new one with each semantic change explained.

### Sequencing

The order of the plans is dependency-safe and differs from the audit's phase and pull-request order. That is not a conformance defect; what the audit's order omitted is an owned row in the registry.

### Contributions, operations and exchange

The typed `PluginRegistrar` stays. A capability answers availability only; a typed contribution is the implementation. Every slot has an explicit owner, key, type, cardinality, order, cache and required-availability contract. There is no generic `ContributionResolver`. Registration is declarative and cache-safe; no runtime handler is built to recognise a key.

Between packages a command is an operation; a read is a bounded view or snapshot port; an in-transaction extension is an immutable fact plus a typed owner operation; a domain event is a process fact; an integration event is an immutable versioned record; a delivery is a separate attempt state. Neither a callback nor an event replaces a query or an authorization. ORM stays an internal mechanism of the owner and a permitted host model-customization SPI. First-party feature runtime paths use no foreign Model, Eloquent Builder or Relation. Legacy public models and ports remain only as host-only deprecated compatibility until a permitted SemVer removal; new code does not use them.

### Durable intent

Configured persistent-change broadcasts, configured new-message offline push, configured agents, external search updates and enabled audit are required integrations with durable intent before commit. Typing, presence and local UI refresh are best effort with a stated recovery. Required projections and dirty marks on the same database are written in Project or Record. A cross-database audit or a network effect is never called an atomic write into a foreign database: the local intent is atomic, delivery is eventual and idempotent, repeated delivery is allowed and has a stable identity. Webhooks keep their own delivery rows; the core ledger does not duplicate them. A shared ledger is justified by several concrete consumers, not by the audit's example.

### HTTP

Typed route groups carry owner, stable group ID, file, prefix, name and the mandatory `chatom.api` middleware policy. The legacy `routes(string)` keeps its behaviour. `chatom.route.enabled` stays the global master switch; a new `core_enabled` turns off core REST only and `disabled_groups` a single group. Webhook, admin and standalone framework scopes are not created: they have no first-party caller and their security policy cannot be derived from the actor API. Such Laravel routes may stay in a package-owned provider with an explicit contract; a scoped protocol is added with a real consumer. This is a deliberate adaptation of T39.

### Read listing

`ChannelListingScope`, `MessageListingScope` and `MessageStreamAggregates` take a caller-owned framework query builder and add an owner-owned predicate or run a strictly bounded aggregate projection; they are the closed list of value-only query seams. Host `ChannelListingPolicy` and `MessageListingPolicy` adapters receive only a specially bounded internal query. Other builder crossings are forbidden. An arbitrary PHP view policy cannot be turned into SQL automatically: a host that overrides the view policy must provide an explicit `ChannelListingPolicy`, otherwise the listing fails closed with `CHANNEL_LISTING_POLICY_REQUIRED`. This tightens the existing unbounded fallback and is documented as such.

### Public compatibility

Existing operation, plugin and schema IDs, tables, routes and wire keys are not renamed. New SPI is added instead of changing the mandatory methods of an old Implement. After a first-party legacy path is migrated it is diagnosed and described; hidden compatibility calls between first-party packages are forbidden. Removal before 1.0 is not assumed without an established release fact.

### Compatibility ledger

The ledger is recorded in `tests/Fixtures/Architecture/baseline.json`: the starting commit, the digests of the API manifests and of the event, schema, config, route and operation identities, the real boundary callsites, the host-only deprecated interfaces, the new SPI and the intentional tightening. The core `ChannelController` index and `MentionController` lookup move from the `viewableChannelIds` PHP fallback to bounded owner listing; a host whose view policy is arbitrary needs the listing adapter and fails with `CHANNEL_LISTING_POLICY_REQUIRED` until it is installed. Detail routes keep the policy semantics. The upgrade guide names these existing endpoints, not only the Forum API.

### Bounded non-goals

| Non-goal | Why |
|---|---|
| Extract each dependency-free driver into a package | No new lifecycle, dependency or security surface; a boundary would only add release cost. |
| Rename Forum directories to the audit layout | Gates enforce ownership and layering; a rename adds churn without a guarantee. |
| Webhook, admin and standalone route scopes | No first-party caller; the policy is not derivable from the actor API. |
| A Forum React adapter | Not in the current product; no consumer or owner. |
| A generic ledger that duplicates Webhook deliveries | Webhooks own a ledger; the generic one serves handlers that have none. |
| Automatic migration of a populated space to another identity | Moving physical data is export/import, not a configuration change. |
| A new calendar support SLA | The published SECURITY and semver policy is the promise. |

### Conformance levels

`scripts/architecture-conformance.php` has three explicit levels over the registry and a separate security check.

- `--check` is structural consistency while developing: the complete fixed set of identifiers, existing sources, explicit future proof references for planned work, real evidence for every verified row, ADR answers for Q rows, bounded non-goals with rationale and a matching registry digest. It is not qualification. An inventory of migration debt is reported as `migration_pending`.
- `--check --qualification` requires every row verified and every required runtime, security, schema, artifact, consumer, static, positive and negative proof to exist and to have run: source SHA, environment, command, outcome, assertions, skips and digest. No planned row, no required skip, no unproven exception and no nonempty migration inventory pass.
- `--check --closure` is qualification plus an independent code review covering exactly 138 IDs and their dispositions. The v1 approved envelope remains an exact-SHA/exact-bundle compatibility path. The v2 final phase reviewer is `claude-code/claude-sonnet-5-5/high` in a fresh read-only session different from every historical and correction writer session. The same model family as a historical P1 writer is permitted by this explicit phase policy. A missing, stale, malformed, design-only or unbound review fails closed.
- `--security-matrix` stays a separate pointed check; its full proof is part of qualification and closure.

The only thing qualification does not need is that final review; its pending state lives in its own envelope, never in a registry row. Deleting a required invariant fails every level, because the identifier set is compiled into the tool and is not a skip mask. The tool never needs its own result as an input to its digest.

A4 and A23 can be verified only while the migration inventories are empty (`tests/Fixtures/Ownership/write-seams.json`, `read-seams.json`) and their behavioral proofs pass. They currently record zero migration debt. A matching inventory digest never turns deferred migration into verified architecture. The repository migration contract is `owner-state-store`; the registry names it without a runtime read of any plan.

### Evidence freeze and bounded correction

Preparation precedes qualification, which precedes the single final phase review and coordinator closure. Preparation runs neither final qualification nor final review. Each registry row records `implementation_owners`, `proof_owner`, `phase_gate`, exact positive/negative selectors and any `remaining_owners`; a verified row cannot retain an unfinished owner. The registry is the 138-row implementation/proof map, not a claim that the final receipts already exist.

The ordinary receipts input is also the writer manifest: `implementation_sessions` contains every writer's provider, model, effort, session, covered implementation `items` and a content-addressed `native` transcript. Every implementation owner, including historical P1 and correction authors, must be represented. Codex native `session_meta`/`turn_context` JSONL and Claude Code `system/init` records are checked against the declared identity. This manifest is evidence supplied to the tool; the tool reads no planning documents.

After source/registry changes, freeze a clean source HEAD and `source_files` (repository-relative paths to SHA-256 fingerprints). Required runs then observe that exact SHA. Qualification and closure require an accessible actual Git HEAD: a nongit copy cannot be qualified with an asserted `--source-sha`. That option only compares with HEAD and cannot override dirty source or changed content. Historical MySQL/PostgreSQL and packed-consumer receipts retain their original observed SHA; they cannot replace final runs. A correction requires fresh required runs and requalification on the accepted SHA. This is deterministic verification and does not authorize a second model review.

Each positive/negative receipt binds `proof_ref`, environment, command, source SHA, exit, assertions and skips to a `raw` runner observation (`path`/`sha256`). The observation repeats those fields and supplies `test_sha256`, a fixture path/hash, `detector_version`, a hashed `output`, and hashed JUnit `reports`. The fixture is a committed `chatom-proof-controls/v1` JSON manifest: `cases[proof_ref]` names the kind, detector version, twin input, expected outcome, diagnostic and named expected assertions. The detector's actual `chatom-detector-report/v1` output contains the executed `cases`, each with `proof_ref`, `kind`, `fixture_sha256`, `detector_version`, `outcome`, `diagnostic` and named assertion results (`actual`, `passed`). The checker compares the exact assertion set and values with the committed control. JUnit must independently contain that canonical case, passing with the same assertion count. A negative control requires the canonical `rejected` outcome and diagnostic. Textual `observations`, `invalid_rejected=true` or arbitrary counts alone cannot prove rejection. A missing-class crash, a stale fixture or a generic green wrapper is insufficient. Every named canonical proof requires its own binding; a shared run/output may support several bindings.

The registry names required jobs in `qualification_checks`: exact command, report format, coverage source and environment, fixed by the checker. Bundle `checks` bind those commands to raw reports; focused invariant `proof_ref` entries cannot substitute for a full job. PHP and isolated package jobs require JUnit coverage of every configured test file and exact case-ID equality with the native unfiltered `--list-tests-xml` inventory (`test_inventory`). Pest's descriptive JUnit names and dataset suffixes are mapped to its native discovery IDs. PHPStan requires its own complete command and native JSON result with zero errors. MySQL/PostgreSQL jobs run through `scripts/test-db.sh` and require passing JUnit cases for every applicable required scenario in `projections.json`, including lock/replay cases; a test checking that scenarios exist cannot substitute. Contracts/docs and consumer jobs retain per-job raw outputs in `chatom-check-jobs/v1` reports (`coverage`, observed `source_sha`, `complete`, `jobs` with exit, skips and output hashes). Required skips fail.

`phase_reviews` preserves the five earlier phase envelopes with their original SHAs and raw hashes; the final review is the sixth phase envelope. A historical `corrected_after` requires a hashed `correction_receipt` (`chatom-phase-correction/v1`) binding the original `raw_review`, reviewed SHA/bundle, accepted SHA/bundle and `accepted_bundle` artifact. It uses the same single-cycle finding dispositions, complete bounded path diff, committed before/after fingerprints, unchanged dependency digest, native correction authors and fresh passing affected positive/negative checks as the final correction protocol. Historical test/fixture hashes are checked against their original Git commit. Open confirmed severe findings or an acceptance label without this chain cannot close a phase. Historical acceptance does not assert approval of later source changes.

V2 preserves the raw model verdict separately from coordinator acceptance:

- `schema=chatom-final-review/v2`, `review_kind=code`, native `reviewer`, `round=1`, exactly 138 `coverage` IDs and matching `dispositions`;
- `reviewed_sha`/`reviewed_bundle_digest` identify the candidate actually reviewed; `source_sha`/`bundle_digest` identify the final qualified candidate;
- `raw_review` contains path, SHA-256 and the original verdict. Its JSON record retains the original reviewer, round, reviewed bindings, coverage, dispositions, verdict and findings. Renaming `verdict` to `corrected_after` is not approval;
- `correction_cycles=0`, `acceptance=approved` requires identical reviewed/accepted bindings and an original approved verdict;
- `correction_cycles=1`, `acceptance=corrected_after` requires the original hashed `reviewed_bundle`, explicit disposition of every raw finding, and a correction `paths` map. Each changed source path names a confirmed fixed finding, before/after fingerprints, affected invariant IDs, fresh positive/negative check binding keys (`ID/kind/proof_ref`) and native correction author sessions. `unchanged_dependency_digest` hashes the complete unchanged source inventory. Every source change must be covered; selected registry contracts remain unchanged.

An unresolved confirmed Major/Blocker, unknown path/check, missing author, second round/cycle, changed contract or stale raw proof blocks closure. A rejected finding needs an explicit reason and `confirmed=false`; a retained Minor needs an explicit bounded disposition. The corrected candidate is accepted by the coordinator on deterministic evidence; it is never described as a second model approval.

Content-addressed evidence lives under `artifacts/architecture/`. That directory and local `var/` outputs are excluded from the source inventory; planning material is never read. Freeze receipts before qualification and the review before closure. Qualification, closure and final-review outputs cannot appear in the qualification bundle; outputs never feed their own input digest. Runtime/scripts/CI remain independent of planning state.

## Answers to Q1-Q57

- **Q1–Q4**: `axiomasoft`, `@axiomasoft`, GitHub `axiomasoft`, PHP `Chatom`; no rename and no replace package.
- **Q5–Q9**: Reactions, Pins and Mentions are a built-in part of the explicitly bounded chat domain; drivers without extra lifecycle or dependencies stay; the minimal core is the listed base models plus safety and kernel.
- **Q10–Q14**: attachments are optional through `MessageFileSource`; Forum has a dedicated configurable space; several conflicting Forum contexts are not supported and the compiler refuses them (`FORUM_MULTIPLE_CONTEXTS`); the host supplies the file model of the space.
- **Q15**: Forum is headless plus Vue; React is not in the current product.
- **Q16**: default Forum database search keeps its own read repository and does not depend on the core `SearchDriver`. Optional external indexing is enabled by a separate `SearchProjectionDefinition` and `SearchProjectionSink`; the read-only `SearchDriver` does not enable a writer automatically. No external engine is needed for Forum search.
- **Q17**: the dirty mark is written synchronously; the expensive rerank is recoverably asynchronous.
- **Q18**: the local audit intent is atomic; the default or external audit store is idempotent and eventually consistent.
- **Q19–Q21**: one owner, exactly one unconditional Persist, mandatory owner Authorize and Reauthorize.
- **Q22**: the existing public normalisation protocol in Prepare and Validate stays; actor, channel and space identity are not replaced; `replaceCommand` is forbidden after Validate. Final validation anchors after contributors stay. Facts are write-once and each output belongs to a defined stage. This is a reasoned adaptation of the audit table, not a new Prepare-only breaking migration.
- **Q23**: foreign extension stages run only in contributable phases; they write only their own data and reach current owner state through a typed port or operation on the same transaction.
- **Q24**: a missing anchor, a cycle or an unstable order is a compile failure.
- **Q25**: type plus a versioned dataschema; existing event names do not change.
- **Q26–Q27**: the Forum domain, integration and delivery catalogue is recorded; process-only events publish no wire payload.
- **Q28–Q29**: shared event payload is privacy-safe; viewer-specific data lives in the viewer read API, and delivery re-checks the actual visibility.
- **Q30**: an existing event type is supported for all of 1.x; a breaking schema is a new type or version.
- **Q31–Q32**: `OutboxConsumer` keeps its durable rows on the same connection, with no network, queue or filesystem; true only after durable staging.
- **Q33–Q37**: generic required handlers have a per-destination ledger, lease, retry, dead and redrive; Webhooks keep their own existing ledger; partial fanout rolls back; duplicate delivery is at least once with a stable key.
- **Q38**: required work is not lost between commit and wakeup; optional presence and typing hints may be lost, explicitly.
- **Q39–Q43**: existing schema IDs, snapshot and append-only steps stay; disable, remove code and drop data are different actions; reinstall uses the journal; a foreign key only to a declared dependency in the same space.
- **Q44**: renaming a populated space is not a configuration change; an unsupported identity change fails closed with remediation (keep the ID or restore the configuration); export/import for moving data is a separate future function, not a hidden migration promise.
- **Q45–Q46**: the existing API plus concrete Forum read ports per use case (host HTTP-independent feed, topic and search), plus immutable cross-package seams.
- **Q47–Q50**: public enums, operation IDs, routes and errors are a versioned compatibility surface, not free internal names.
- **Q51–Q55**: independent versions, tags, splits, changelogs and packed archives; publication is separate, the local build proves the source delivery.
- **Q56**: no new calendar support SLA; the published SECURITY and semver policy stays; the supported version ranges are proven with minimum and current dependencies.
- **Q57**: a deprecation is declared explicitly; removal not before the next major and at least one minor under the existing policy.

## Consequences

- The registry is the single list of obligations. A row changes only with a reviewed registry digest update; a deleted row fails every level.
- Planned rows name where their proof will stand. When a later change places a proof elsewhere, the row is amended in the same change as the proof, never loosened to pass.
- Existing guarantees need regression proof, not a claim; no obligation has an implicit deferral or a TODO.
- The compatibility ledger lists host-only deprecated interfaces and the new SPI separately, so no first-party path hides behind a compatibility call.
