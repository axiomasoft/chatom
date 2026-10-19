---
title: "ADR-0001: Package structure canon"
description: Why chatom's src/ layout is layer-first with domain sub-namespaces, the closed list of allowed top-level directories, and the rules for placing a new class.
outline: [2, 3]
---

# ADR-0001: Package structure canon

## Status

Superseded in part by ADR-0006: [Package boundary for 1.0](/architecture/adr/0006-package-boundary-1-0) replaces the single-package distribution with core and independently delivered feature packages. [ADR-0007](/architecture/adr/0007-package-dependency-graph), [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle) and [ADR-0009](/architecture/adr/0009-versioning-and-publishing) define dependencies, data ownership and releases. Module-first organization remains the layout within each package.

Superseded by the feature-module layout described in [Package structure](/architecture/structure#feature-modules): every core capability is now a module (`Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}` with the implementation under `Internal\`), enforced by the architecture suite. This record is kept for the reasoning that led there.

## Context

chatom's `src/` layout was tried once as domain-first (`src/Channels/{Model,Service,Repository}`, `src/Messages/{...}`) and rolled back in favor of **technical layers at the root, with domain sub-folders inside them**. This ADR turns that decision into a checkable rule, because a layout convention that only lives in memory gets re-litigated by the next contributor at the first inconvenience.


Once the package count grows past one, layout stops being a matter of taste: with ten packages, three of which are maintained by different people, an unwritten convention produces ten different trees and makes navigation — for humans and for agents alike — effectively impossible.

Two other packages in the same ecosystem (vaulter, azguard) already converged on the same shape independently, which is treated as external validation of "layer-first + domain sub-namespace" rather than grounds for inventing something different.

## Decision

### Base rule: layer-first + domain sub-folder

1. The top level of `src/` is **either a technical layer or a cross-layer domain subsystem, and nothing else**. The list of allowed names is closed (see below).
2. Inside a layer, classes are grouped by a **domain sub-folder** named after a glossary term (PascalCase, plural): `Models/Channels/Channel.php`, `Services/Messages/MessageService.php`, `Contracts/Reactions/ReactionRepository.php`. A flat layer without sub-folders is fine as long as it holds fewer than two domains (e.g. `Facades/`, `Spaces/`, `Schema/`).
3. A domain that spans multiple layers may get its own **top-level domain folder**, but only under three simultaneous conditions (see [Top-level domain folders](#when-a-subsystem-earns-a-top-level-domain-folder)).
4. The root of `src/` carries exactly two classes: the package manager and its service provider (plus, in the core package, the declared facade-manager entry point `Chatom`). A third loose file in the root is a signal that a class never got assigned a layer — it belongs in a layer, not the root.

### Closed list of top-level directories

The list below is **closed**: a name that isn't in it does not appear in `src/`. Extending it requires a new row here plus a decision-log entry. Catch-all language ("and others as needed", "misc") is explicitly forbidden. Not every package carries every directory — a four-file package legitimately has four directories.

| Directory | Purpose | Does **not** belong here |
| --- | --- | --- |
| `src/` root | Package manager and its service provider — the container entry point | Domain classes, utilities, traits — each has its own layer |
| `Contracts/` | Public interfaces — the single address for the package's public surface; domain sub-folder inside | Abstract classes, traits, value objects, any implementation; an interface not meant for consumers |
| `Models/` | Eloquent models, plus `Models/Concerns/` for model-only traits | Storage queries (`Repositories/`), access rules (`Policies/`), DTOs |
| `Data/` | Immutable DTOs at a service/pipe/driver/command boundary | Domain value objects with behaviour, models, response resources |
| `Enums/` | This package's domain backed-enums, grouped by domain sub-folder | An enum whose cases belong to a different domain |
| `Events/` | Event classes (an event = a state transition) | Listeners, broadcast transport |
| `Exceptions/` | Domain exceptions extending the package's base exception | Framework exceptions playing a domain role; an exception without a declared error code |
| `Http/` | Transport layer — the one place in core allowed a nested layer mirror (`Controllers/ Requests/ Resources/ Middleware/ UserResolution/`) | Domain rules, direct writes bypassing a repository |
| `Repositories/` | Storage-contract implementations — the swap seam; domain sub-folder inside | Business rules, authorization, computation over results |
| `Services/` | Domain evaluators/orchestrators, grouped by domain | A cross-layer subsystem in full (→ top-level domain folder); a single mutation with a command DTO (→ `Actions/`) |
| `Actions/` | One mutation, one class, a command DTO input | Reads/projections; "can this happen" evaluators |
| `Policies/` | Laravel policies and the space policy resolver | The channel-type grant matrix — that's a `Services/ChannelTypes/` evaluator |
| `Jobs/` | Queued jobs | Anything in the **core** package — core must never require `illuminate/queue` |
| `Listeners/` | Domain event listeners | Send-pipeline pipes — those have their own position and layer |
| `Console/` | `Console/Commands/` (artisan commands), `Console/Concerns/` (shared traits) | Domain logic — a command parses input and calls a service, it doesn't decide |
| `Facades/` | One facade per manager, with an `@method` docblock in parity with the proxy | Static "convenience" helpers with no manager behind them |
| `Schema/` | Table-shape builders and `IdStrategy` implementations | The migration files themselves — those live in `database/migrations/` |
| `Spaces/` | The space mechanism: value object, abstract provider, registry, resolvers | Consumer space *models* — those are `Models/` |
| `Pipeline/` | Send pipeline: pipeline + context at the layer root, `Pipeline/Pipes/`, `Pipeline/Concerns/` | Event listeners, queued jobs |
| `Drivers/` | Implementations of a declared infrastructure seam (`chatom.drivers.*`) or a contract-bind seam; sub-folder = seam name | Domain services that *use* a driver; the seam's own contract (that's `Contracts/Drivers/`) |
| `Handlers/` | Implementations of registered handler contracts (extension handlers, agent handlers) | Driver-seam implementations, domain services |
| `Testing/` | Fakes/stubs meant for **consumer** and sibling-package tests | This package's own test-suite utilities — those go in `tests/` |
| `Support/` | Infrastructure-neutral utilities not owned by any domain (e.g. a typed config wrapper) | Domain registries, presets, value objects — those all have a domain |
| `<Domain>/` | A cross-layer domain subsystem, under the three conditions below. At the time, the only core instance was `Reactions/` ([ADR-0003](/architecture/adr/0003-reactions-feature-first-pilot)) | A domain that fits entirely in one layer; a folder that duplicates a layer name; a second capability copied from the Reactions pilot without a new ADR |

### When a subsystem earns a top-level domain folder

All three conditions must hold simultaneously:

1. The subsystem carries classes of **at least three different roles** (e.g. value object + validator + renderer) — split by layer it would land on at least three addresses.
2. The subsystem stays **entirely inside one package** — otherwise the package boundary decides its address, not this canon.
3. The subsystem has a **declared public entry point** — a contract, registry, or class named in the extension-points registry or the public-surface contract.

Closed instance list in core at the time: `Reactions/` only (ADR-0003). The pilot was later extended to every capability; see the status above.

### Six recurring placement calls

- **Domain contract vs. driver contract** — both live in `Contracts/`, distinguished by sub-folder. A contract that is a key in `chatom.drivers.*` is a *seam* and stays in core with its infrastructure-neutral implementation even if its domain moves out; a plain domain contract moves with its domain.
- **DTO vs. value object** — `Data/` carries immutable transfer-only objects (constructor + getters); a value object with a *behavioural* method (answers "may/can/allows") belongs in its subsystem's domain folder, not `Data/` or `Support/`.
- **Domain service vs. top-level subsystem** — default is `Services/<Domain>/`; a top-level domain folder is earned only by the three-condition test above.
- **`Concerns/` placement** — a trait lives in `Concerns/` of the layer whose classes actually use it. There is no top-level `Concerns/` — a trait shared across two layers is a sign of a hidden subsystem or contract, not a shared-trait folder.
- **Seam implementation vs. seam consumer** — the implementation of a declared seam goes in `Drivers/<Seam>/`; a domain class that merely *calls* the seam stays in its own layer.
- **Extension node handler vs. feature package vs. test fake** — three different obligations get three different addresses: handling a document node (`Handlers/`), implementing a core seam (`Drivers/`), and giving a consumer a fake for tests (`Testing/`).

### Nested layer mirrors

A subsystem earns a **nested** mirror of the layer structure (its own `Contracts/`, `Models/`, etc.) only when it carries its **own public contracts** that cannot be hoisted into the package's `Contracts/` without becoming part of the package's surface. In core today, exactly one subsystem qualifies — `Http/` — and it mirrors *transport* layers, not domain layers, and introduces no contracts of its own; the architecture test treats it as a named, allow-listed exception rather than disabling the check.

### Namespace = path from `src/`

Root namespace is declared via PSR-4 in the package's `composer.json` and points at `src/`. The nested namespace is **identical** to the path from `src/` — a mismatch is a defect, not a style choice. Namespace segments are PascalCase; the domain segment comes from the glossary (plural); the technical segment comes from the closed directory list. Terms the glossary forbids (`channel`, `channel`, `plugin`, `plugin`) never appear as a namespace segment or directory name.

### Uniformity across packages

The same purpose gets the same directory name in every package: mutations are always `Actions/`, listeners are always `Listeners/`, consumer-facing fakes are always `Testing/`. A package may not invent a synonym for an already-allowed name (`Commands/` instead of `Console/Commands/`, `Repository/` instead of `Repositories/`, `Helpers/` instead of `Support/`).

### Forbidden forms

| Form | Why it's forbidden |
| --- | --- |
| A dump folder — a directory whose purpose is "everything else" | No criterion means the rule is unfalsifiable — a rule with no boundary is never violated and so guards nothing |
| A domain name inside a **technical** top-level folder name (`ForumServices/`, `MessageModels/`) | The layer stops being a layer; domain has to be a sub-folder or the directory count grows as layers × domains |
| A technical name inside a **domain** sub-folder (`Models/Space/`, `Services/Helpers/`) | The sub-folder must name a domain from the glossary; a technical name inside a layer hides which domain the class belongs to |
| An enum or contract whose cases/methods belong to a **different** domain | Direct domain leakage into a frozen core element |
| A class in the `src/` root that isn't the manager or the service provider | The root is the package's entry point; a third loose file there invites a fourth |
| A namespace that doesn't match the path from `src/`, or a directory outside the closed list | Breaks PSR-4 autoloading and FQCN-based navigation |

### Exception procedure

Deviating from any rule above requires **all three** of: a new row in this ADR (or a new line under the nested-mirror section), a decision-log entry linking to that row, and a named, allow-listed exception in the relevant architecture test (never a disabled check). Missing any one of the three is a canon violation, not an exception.

## Consequences

**What becomes possible.** A new class is placed without discussion — layer from the closed list, domain sub-folder from the glossary, and the six recurring placement calls cover the disputed cases. Every package gets the same tree shape, so FQCN-based navigation is mechanical for humans and agents alike, and code review stops depending on who wrote a given package. Most of the canon is enforceable by architecture tests; the handful that aren't are named explicitly as review rules rather than silently assumed.

**What becomes an ongoing obligation.** Moving a domain out into its own package must follow the three-phase namespace-move discipline (alias → replace `use` → hard rename anchored on FQCN) rather than a single rename commit. Every new architecture test implied by this canon needs an owner. Generators/stubs must place generated classes into an allowed directory — a generator that violates the canon is the worst kind of violation, because it's reproducible.

**What this costs.** The closed directory list means every new directory costs a decision-log entry — a deliberate tax, because an open list ("and others as needed") makes the canon unfalsifiable. A few placement rules (DTO vs. value object, service vs. subsystem, the `Space`-as-term-vs-technical-name ambiguity) remain review rules with no mechanical gate, and that is recorded rather than glossed over.

## Alternatives considered

**Purely domain-first top level** (`src/Channels/{Model,Service,Repository}`, …) — rejected. It was already tried and rolled back once; re-litigating it silently is not acceptable. It also diverges from both sibling packages in the ecosystem, and it travels badly when a domain later moves to its own package, since `Http/`, `Contracts/` and `Schema/` would have to be duplicated per domain folder.

**Flat layout with no sub-folders** (every model in one `Models/` list, every service in one `Services/` list) — rejected. At core's actual size (hundreds of files, dozens in `Http/` and `Services/`) a layer without domain sub-folders degrades into an alphabetical list where domain membership is only legible from the class name — and it makes moving a domain to its own package a file-by-file enumeration instead of a folder move.

**Layer-first without top-level domain folders at all** (rule 3 removed; a three-role subsystem like `Content/` split into `Data/Content` + `Services/Content` + `Support/Content`) — rejected. A subsystem with three roles would get three addresses and its boundary would stop being visible in the tree, at the exact moment it is the mechanism the extension framework is built around. The compromise taken is the three mandatory conditions plus a closed instance list, so a domain folder can't become a "whatever's convenient" escape hatch.

**Leave the canon unwritten** (memory + review only) — rejected. This already happened once and cost a full rollback commit; without an ADR and an architecture test, the second rollback is strictly more expensive, because after the first release a namespace move also breaks every consumer's `use` statements and published config.

## See also

- [Spaces (embeddable modules)](/concepts/spaces) — the mechanism whose registry and provider classes this canon places.
- [ADR-0002: partitioning and upgrade path](/architecture/adr/0002-partitioning-and-upgrade-path)
- [Data model reference](/reference/data-model)
