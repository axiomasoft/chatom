---
title: "ADR-0004: Architecture gate allowlists"
status: superseded
date: 2026-09-24
---

# ADR-0004: Architecture gate allowlists

## Status

Superseded. The `\Internal\` boundary and strict API classification replaced the implementer prefix list below; see [Layer dependency rules](/architecture/layering-rules) and [API layers](/reference/api-layers). The rule that an exception needs both an ADR row and a named allowlist entry still holds. Kept as the record of the earlier allowlists.

## Context

Layering-rules L1–L4 and the ServiceProvider canon must fail on a representative violation. Companions already import some caller-public core types that are not `Contracts/**` (models, HTTP base controller, space/schema/support). Treating every such import as RED would fail the live tree without a product change.

## Decision

| Rule | What fails | Exact exception |
|:--|:--|:--|
| L1 core→companion | `use`/`extends`/`implements` of `Chatom\{Forum,Poll,Voice,Delivery,Attachments,Search,Push}\` and `Chatom\Presence\Package\` from `packages/core/src` | engine-owned `Chatom\Realtime\Internal\Drivers\ArrayPresenceStore` (null/array default stays in core) |
| L3 companion→internal core | companion `use` of a type that still lives under `packages/core/src` in `Repositories\`, `Operations\`, `Reactions\`, `Configuration\`, `Diagnostics\` | `IMPLEMENTER_PUBLIC_PREFIXES` including `ChatManager` (driver resolution), `Capabilities\` (compiled absence), Contracts, Facades, Models, Enums, Events, Exceptions, Http, Spaces, Pipeline, Schema, Support, Content, Policies, Data, ChannelTypes/Extensions/Viewer. A companion class that only still *looks* like `Chatom\Repositories\` because its public FQCN is retained in the companion package is not a core import. |
| L4 foreign-table write | `Schema::table` / `DB::table` / query-builder `from` against a table owned by another package | none in application PHP; a package may `Schema::table` only its owned names |
| Resources without I/O | Eloquent/DB write or query in a `*Resource.php` | none; MessageResource may resolve nodes through a service, not through `DB::` / `::query()` |
| Config-cache-safe provider | `register()` calling `loadRoutesFrom`, `loadMigrationsFrom`, `Gate::`, `Event::`, `publishes`, `commands` | none |

The API classification explicitly exposes `ActorRef` (also present in exported operation signatures), `Audits`, and `Signals` to companions for operator audit and telemetry. The L3 allowlist names these three classes exactly; their surrounding internal namespaces remain closed.

`Chatom\Http\Internal\Controllers\Controller` stays on the implementer allowlist because it is the declared HTTP adapter base, not a domain service.

## Consequences

Injected fixtures under `tests/Arch/fixtures/gates/` must fail the matching scanner. Restoring the live tree must pass. Adding a new exception requires editing this ADR and the allowlist together.
