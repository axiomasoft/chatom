---
id: D13
date: 2026-09-23
status: accepted
item: P01.5
items: [P01.5, P01.6, P07.1, P07.3]
supersedes: []
superseded_by: null
---
# D13 — One semantic surface, existing routes and envelopes

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-026, Q-P01-032; `foundation.md` F09; `findings/P00/compatibility-mode.md`; `findings/P00/public-surface-inventory.md` PS-ROUTES-CORE, PS-ENVELOPE, PS-ERRORS, PS-CURSOR; `docs/reference/rest-wire.md`; `docs/reference/events-wire.md`; `findings/P01/surface-contract-matrix.md`. S17 RFC 9457, S19 OpenAPI 3.1.1, and S20 CloudEvents 1.0.2 are discovery comparisons in `research/sources.md`. They are not adopted.

## Решение

Each operation family has one meaning on every surface that exposes it. A surface that does not expose the family is an explicit `none`, not a second meaning. The existing core route names, relative paths, `{data, meta}` success envelope, declared error envelope, and the existing event envelope stay until P07 proves a change. Stable machine errors are declared product codes. They are not exception class names and not human messages. Identifiers on JSON are strings. OpenAPI 3.1 is a candidate description of that contract after a toolchain check. It is not a second source of truth and it is not adopted in this record. RFC 9457 and CloudEvents may later be adapters. They are not a second required error form or a second required event form. A route is not required to be a REST noun.

## Почему

F09 asks for one resource-schema family and forbids both a class-name error and a broadcast of the current user's whole resource. The current renderer still derives `error` from the exception base name (`ChatomServiceProvider::errorCode`). That is the defect this record rejects. The documented registry already says a code is a frozen literal. Replacing the envelope with `application/problem+json`, or the event envelope with CloudEvents, would be a second public form. Compatibility mode is `migration/deprecation`: absence of a public registry record did not prove there is no consumer, so a clean break is not available. Route renames for noun purity would be breaking under `docs/reference/rest-wire.md` without a deprecation window. This record affirms the pre-v2 D13 default. P07.1 checks the toolchain before any OpenAPI baseline. P07.3 maps product codes onto the existing error registry and does not add a parallel body.

## Consequences

P01.6 treats a second mandatory error or event form, a route rename, or a numeric JSON id as drift against this record. P07.1 may adopt OpenAPI 3.1 only as a description of the kept contract, after the toolchain check, and must not generate a divergent TypeScript source of truth. P07.3 keeps meaningful routes and the current envelopes, replaces class-name derivation with declared codes, and classifies each code change as additive or breaking under the P00 mode. HTTP status numbers are that item's mapping. This record does not freeze a status table.
