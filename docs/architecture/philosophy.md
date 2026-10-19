---
title: Design philosophy
description: The ten architectural principles governing the 1.0 core and feature packages.
outline: [2, 3]
---

> Status: target architecture for 1.0 (ADR-0006…0009); the repository reaches it at the end of the extraction.

# Design philosophy

Chatom supplies a Laravel chat engine on which independently delivered products can build. Core owns the base chat vocabulary and safe extension protocol. Packages own optional features and their installation, dependencies, data and versions. [ADR-0006](/architecture/adr/0006-package-boundary-1-0) fixes this boundary so the modules-versus-packages debate is not repeated without a new fact that changes the criterion.

## Ten principles

1. **Core is protocol, safety and the chat domain.** It defines how extensions connect and execute safely and owns actor, space, channel, member, message and document. It does not know which optional products exist.
2. **Packages determine delivery and versions; modules organize implementation.** Every package retains module-first organization: `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}`, with implementation under `Internal\`.
3. **Every business-state change goes through an operation pipeline.** Fixed phases from Prepare through AfterCommit preserve receipts, outbox and reauthorization under lock.
4. **Events report facts.** Queries use ports/contracts, writes use operations and reactions after commit use outbox. An event does not replace a command or query.
5. **Required work after commit is recorded before commit.** Use Project/Record inside the transaction or durable outbox-consumer state. AfterCommit is best-effort only.
6. **A package owns its data, schema and projections.** Only the owner writes its rows, including writes requested through its operation/port. Packages do not alter foreign tables. Data extensions use companion tables, as specified in [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle).
7. **Packages know only declared public dependencies.** Runtime references use `#[Api]`/`#[Spi]` types from Composer `require`. The graph is acyclic and core depends on no optional package. Tests may additionally use public types from `require-dev`; foreign `\Internal\` remains forbidden. [ADR-0007](/architecture/adr/0007-package-dependency-graph) gives the complete rules.
8. **Capabilities describe availability in a space; typed registrar methods connect implementations.** `PluginRegistrar` exposes the extension points. No service locator is introduced.
9. **Public surface is a budget and a compatibility promise.** Every new public symbol needs an identified caller, a reason it cannot be internal and a compatibility check.
10. **An architectural rule requires an automated check.** A rule without executable enforcement does not count as an architectural rule.

## How the principles are checked

These are the target enforcement points as extraction reaches the 1.0 architecture:

| Principles | Enforcement |
| --- | --- |
| 1, 7 | `tests/Arch/PackageGraphTest.php`, `PackageBoundaryTest.php`, `OwnershipGateTest` |
| 2 | `tests/Arch/ArchitectureGatesTest.php` |
| 3 | `PipelineCompiler`: exactly one Persist and owner Reauthorize; `tests/Unit/Operations/*` |
| 5 | `tests/Arch/AfterCommitStagesTest.php` |
| 6 | Schema-component compile checks; `tests/Integration/Schema/CompanionTablePolicyTest.php` |
| 8 | `tests/Arch/PluginRegistrarTypesTest.php` |
| 9 | `ApiClassificationTest`, `ApiManifestTest` and per-package compatibility checks |

Public surface and persisted identities survive extraction: moving a feature changes its delivery path, not its FQCNs, plugin IDs, schema steps, tables, routes or wire identities. [ADR-0009](/architecture/adr/0009-versioning-and-publishing) gives each package an independent compatibility lifecycle after the common 1.0.0 start.

## See also

- [Core boundary](/architecture/core-boundary)
- [Package structure](/architecture/structure)
- [Layer dependency rules](/architecture/layering-rules)
