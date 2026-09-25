---
title: Package structure
description: How chatom is laid out as a monorepo of Packagist packages — the metapackage, the composer graph, namespaces, directory conventions, publishables and the ServiceProvider canon.
outline: [2, 3]
---

# Package structure

chatom ships as a monorepo of independently publishable Packagist packages. This page explains the composition of that monorepo, the composer graph between packages, the namespace and directory conventions each package follows, and the canon its service providers are held to. It complements [Core boundary](./core-boundary), which explains *what* lives where — this page is about the physical form that decision takes.

## Package composition

The monorepo is a single git repository. Its root `composer.json` exists for local development (path repositories and shared dev dependencies). Installable artifacts are built from `packages/*`; publishing split repositories is a separate release step.

**Actual install (D24).** The engine that exists is `axioma-studio/chatom` (`Chatom\`, `packages/core`). It is not a metapackage, and `axioma-studio/chatom-core` is not a package. Batteries-included install is the new metapackage `axioma-studio/chatom-full`. Forum, poll, and voice keep the Composer names `chatom/forum`, `chatom/poll`, and `chatom/voice`.

| Package | Role | Namespace | Requires |
| --- | --- | --- | --- |
| `axioma-studio/chatom` | Engine | `Chatom\` | `php`, `illuminate/*` — and nothing else |
| `axioma-studio/chatom-full` | Metapackage ("batteries included") | none | engine + delivery + attachments + presence at `self.version` |
| `axioma-studio/chatom-delivery` | Companion | `Chatom\Delivery\` | engine `^0.1` |
| `axioma-studio/chatom-attachments` | Companion | `Chatom\Attachments\` | engine `^0.1` |
| `axioma-studio/chatom-presence` | Companion | `Chatom\Presence\` | engine `^0.1` |
| `axioma-studio/chatom-search` | Companion, not in the metapackage | `Chatom\Search\` | engine `^0.1`; `suggest` on the engine |
| `axioma-studio/chatom-push` | Companion, not in the metapackage | `Chatom\Push\` | engine `^0.1`; `suggest` on the engine |
| `chatom/forum` | Companion | `Chatom\Forum\` | engine `^0.1` |
| `chatom/poll` | Companion | `Chatom\Poll\` | engine `^0.1` |
| `chatom/voice` | Companion | `Chatom\Voice\` | engine `^0.1` and `axioma-studio/chatom-attachments` |

The table that named `axioma-studio/chatom` as an empty metapackage and `axioma-studio/chatom-core` as the engine is rejected for this compatibility window.

::: tip Why the delivery package is called "delivery," not "webhooks"
The package carries two independent mechanisms with different delivery guarantees: at-least-once webhook delivery through a transactional outbox, and fire-and-forget realtime broadcasting issued right after the database commit. A name built around only one of the two would mislead whoever is looking for the other.
:::

## The metapackage

```json
{
    "name": "axioma-studio/chatom-full",
    "type": "metapackage",
    "require": {
        "axioma-studio/chatom": "self.version",
        "axioma-studio/chatom-delivery": "self.version",
        "axioma-studio/chatom-attachments": "self.version",
        "axioma-studio/chatom-presence": "self.version"
    }
}
```

A `type: metapackage` carries no files and no autoloader — it exists purely to require its four constituents at a matching version. It intentionally does **not** use composer's `replace`: `replace` would declare that the metapackage *contains* the code of its constituents, which would break the normal "install the batteries-included bundle, then add search on top" flow. The metapackage uses `self.version`; independently installed companions currently require the engine at `^0.1`.

**Why search and push are excluded from the metapackage.** Search defaults to a null driver in the core and only becomes useful with an external engine — that's a deliberate choice by the consumer, not a default. Push has zero real drivers in the monorepo today; shipping it by default would promise working notifications that don't exist. Both remain `suggest` entries on the core instead.

### Two install paths, both observable

```sh chatom-claim=INST-ENGINE-REQUIRE
# Bare engine only. Null drivers. No queue, disk, Redis, or search engine.
composer require axioma-studio/chatom
```

```sh chatom-claim=INST-FULL-REQUIRE
# Batteries included: engine + delivery + attachments + presence
composer require axioma-studio/chatom-full
```

Installing the bare engine leaves `chatom.drivers.*` resolved entirely to infrastructure-free implementations (a null broadcast/storage/push/search driver, an array-backed presence store); the "comments on an entity" scenario — create a channel, send, read the feed, react, mention — works end to end with zero queues, file disks, Redis or external search engines. This is the shape [`core-boundary.md`](./core-boundary) calls the L0 profile.

## The composer graph

Dependencies point toward the engine: the metapackage requires the engine and three companions; companions require the engine, and voice also requires attachments.

```
axioma-studio/chatom-full  (metapackage)
├── axioma-studio/chatom             ← engine: php + illuminate/*
├── axioma-studio/chatom-delivery    → axioma-studio/chatom
├── axioma-studio/chatom-attachments → axioma-studio/chatom
└── axioma-studio/chatom-presence    → axioma-studio/chatom

installed separately, outside the metapackage:
    axioma-studio/chatom-search      → axioma-studio/chatom
    axioma-studio/chatom-push        → axioma-studio/chatom
    chatom/forum                     → axioma-studio/chatom
    chatom/poll                      → axioma-studio/chatom
    chatom/voice                     → axioma-studio/chatom + axioma-studio/chatom-attachments
```

The new `chatom-full` metapackage keeps its four constituents at `self.version`. Other companions currently use `^0.1` constraints. Release tagging and split publication are handled by the release phase.

**Cross-package edges, and why each is a `require` or a `suggest`:**

| Edge | Form | Why |
| --- | --- | --- |
| `chatom/voice` → `axioma-studio/chatom-attachments` | `require` | Voice needs the attachment storage lifecycle; its probe contract remains in the engine |
| `chatom-push` → presence | `suggest` (not `require`) | The push pipe reads the presence-store contract, which is a driver axis that stays in the *core* — push depends on the core, not on the presence package. Without the presence package, the axis simply resolves to the core's array-backed store |
| `chatom-presence` → broadcast | `suggest` (not `require`) | The typing service publishes through the broadcast-driver contract, which also stays in the core; the real driver is supplied by `chatom-delivery`. Without it, typing indicators resolve to the null broadcast driver and simply don't broadcast — the package still installs and works |

The core's own `require` is limited to `php` and `illuminate/*`, and nothing else — this is treated as an invariant the core must not regress on, checked directly by reading its `composer.json`.

## Namespace scheme

The four extracted companions map `Chatom\\` to `src/`, so relocated classes keep their public FQCNs at namespace-matching paths. Other packages retain the narrower namespace maps declared in their Composer manifests.

| Package | Root namespace | Code directory |
| --- | --- | --- |
| `axioma-studio/chatom` | `Chatom\` | `packages/core/src` |
| `axioma-studio/chatom-delivery` | `Chatom\Delivery\` | `packages/delivery/src` |
| `axioma-studio/chatom-attachments` | `Chatom\Attachments\` | `packages/attachments/src` |
| `axioma-studio/chatom-presence` | `Chatom\Presence\` | `packages/presence/src` |
| `axioma-studio/chatom-search` | `Chatom\Search\` | `packages/search/src` |
| `axioma-studio/chatom-push` | `Chatom\Push\` | `packages/push/src` |
| `chatom/forum` | `Chatom\Forum\` | `packages/forum/src` |
| `chatom/poll` | `Chatom\Poll\` | `packages/poll/src` |
| `chatom/voice` | `Chatom\Voice\` | `packages/voice/src` |

The current integration and architecture suites live under the monorepo's top-level `tests/`. Packed consumer tests run from disposable Laravel applications so root autoload and development dependencies cannot mask missing package edges.

### Naming the nested namespace

1. **The first-level technical segment** comes from a closed, documented list (`Models`, `Services`, `Contracts`, `Http`, `Drivers`, `Handlers`, `Testing`, `Console`, `Policies`, `Repositories`, `Pipeline`, `Panels`, `Schema`, `Facades`, `Events`, `Exceptions`, `Enums`, `Data`, `Jobs`, `Listeners`, `Actions`, and a handful of cross-cutting domain namespaces such as `Content`, `ChannelTypes`, `Extensions`). A synonym for an already-allowed name is not introduced — no `Commands\` next to `Console\Commands\`, no `Helpers\` next to `Support\`.
2. **The second-level domain segment** is a glossary term in PascalCase, plural: `Chatom\Models\Channels\`, `Chatom\Services\Messages\`, `Chatom\Contracts\Reactions\`.
3. **A term the glossary reserves for a feature package** (`Room`, `Conversation`, `Participant`, `Plugin`, `Addon`, `Topic`, and similar) never appears as a core namespace segment. A feature package is free to use its own vocabulary for its own projection — `Chatom\Forum\Models\Topics\` is legitimate, because the forum owns the term `topic` — but it may not redefine a term the core already uses.
4. **A cross-layer domain subsystem** gets its own first-level segment: `Chatom\Content\`, `Chatom\ChannelTypes\`, `Chatom\Extensions\`.
5. **Test namespaces** mirror the code namespace with `Tests` inserted right after the root namespace: `Chatom\Tests\Feature\Channels\`, `Chatom\Forum\Tests\Unit\Votes\`.

### Directory canon inside a package

Each top-level directory under `src/` maps to a role, and the mapping is enforced by an architecture test rather than left to reviewer taste:

| Directory | Role |
| --- | --- |
| `Contracts/` | The package's public interfaces — the single address for its published API surface |
| `Facades/` | Thin facades over a manager, one class per facade |
| `Models/` | Eloquent models, grouped by domain subfolder (`Models/Channels/`, `Models/Messages/`, …) |
| `Data/` | DTOs |
| `Services/` | Domain services, grouped by subdomain |
| `Repositories/` | Read/store repository implementations behind a swappable contract |
| `Http/` | Controllers, requests, resources, middleware — the one directory allowed to mirror another set of layers underneath it (`Http/Controllers/`, `Http/Requests/`, `Http/Resources/`) |
| `Drivers/<seam>/` | Implementations of a declared driver-axis contract, one subdirectory per seam |
| `Pipeline/` | Send-pipeline pipes |
| `Panels/` | The panel mechanism (provider base class, registry, value object) |
| `Policies/` | Authorization policies, doubling as the base classes a panel overrides |
| `Schema/` | Table builders and id-strategy resolution — not migration files themselves, which live under `database/migrations/` |
| `Console/Commands/` | Artisan commands |
| `Events/`, `Exceptions/`, `Enums/`, `Jobs/`, `Listeners/`, `Actions/` | What the name says |
| `Reactions/` | P09.4 feature-first pilot only (ADR-0003). Public FQCNs stay as bridges under the technical folders | A second capability folder copied from this pilot |
| `Testing/` | Fakes that make a contract seam's guarantee testable without the real infrastructure behind it (for example a fake attachment probe so a suite doesn't need a real `ffprobe` binary) |

A directory that reflects a specific subsystem rather than a technical role — an interface's concrete implementation folder named after that one interface, say — is treated as a naming smell: accepting it would mean opening the closed directory list to one entry per seam per package, which quickly becomes unreadable. Implementations of a driver-axis contract belong under `Drivers/<Seam>/` regardless of how tempting a more specific name feels.

A value object with real behaviour (not just data) belongs in its own domain subdirectory, not in `Data/` (reserved for plain DTOs) or `Support/` (reserved for infrastructure-agnostic, domain-free utility classes). A `Support/` directory that accumulates domain logic alongside genuine utilities is a sign that logic needs its own home — chatom's own core keeps exactly one class in `Support/` for this reason, everything else domain-shaped has moved to a named subsystem directory.

## Publishables and the install command

**Publish tags** are owned by the package that publishes the resource. The engine currently uses `chatom-config` and `chatom-migrations`; extracted packages use tags such as `chatom-delivery-migrations` and `chatom-attachments-migrations`.

A package only gets a `-config` publish tag if it owns its **own root config key and file**. A package that only merges a subtree into someone else's root key (for example `chatom.presence.*` from inside the presence package) does not get a publishable file of its own — publishing it would make Laravel treat the fragment as its own root config key, which no longer matches where the code actually reads it. Overriding such a key is done by editing your own published `config/chatom.php`, which wins in the merge.

**A publish tag must never be required for the package to work.** A package that only starts once you've run `vendor:publish` has turned publication into a hidden installation step; every package's test suite runs without performing any publication.

**Migrations are loaded, not published.** The core (and every package that ships its own tables) registers its migrations via `loadMigrationsFrom()` in `boot()`; it does not additionally publish them as a tag. The package remains the single source of truth for its own schema, which matters because it is the package — not a copy the consumer edited — that ships corrective migrations later (an index for keyset pagination, an upgrade path for partitioning). A consumer who wants to see a migration before running it reads it in `vendor/` and runs `artisan migrate --pretend`; a consumer who needs a genuinely different table shape (a different key type, different indexes) adds their own follow-up migration against the package's tables rather than forking the shipped one.

**Artisan command naming** follows a small, closed set of rules:

1. Every command in the monorepo lives under the `chatom:` root segment — `php artisan list chatom` shows the full set regardless of which packages happen to be installed. There is no package-specific top segment for the core.
2. A feature package's command carries the package name as the second segment: `chatom:<package>:<action>` — so "whose cron breaks if this package is removed" is answerable straight from the command name.
3. Generators live under the `chatom:make:` group — a colon separates the group, a hyphen joins a multi-word name for one entity (`chatom:make:panel-migration`).
4. An action name is singular, kebab-case, without the vendor and without repeating a segment — a command producing one file is named in the singular.

**Behaviour when a companion package is missing** follows a single rule: **the install command is a no-op with a hint; a generator fails loud with the package's name.** Running the install command with zero companion packages installed publishes only the core's own configuration and prints the list of *available* layers (from the core's `suggest` entries) — it never treats a missing companion package as an error, because installing the bare engine is a legitimate path, not an unfinished one. A generator that needs a companion package the consumer hasn't installed stops before writing a single file and names the exact `composer require` command that would fix it — silently generating a skeleton for a package that isn't there would only surface as a broken request later.

## The ServiceProvider canon

Every package in the monorepo — including every feature and extension package — uses a plain `Illuminate\Support\ServiceProvider`, not a third-party package-tooling base class. The core's own composer graph is limited to `php` and `illuminate/*`; pulling in a package-tooling dependency for the core would violate that constraint directly, and keeping one canon across every package (rather than a different base class for the core versus feature packages) keeps the rules that follow checkable with a single arch test regardless of which package you're reading.

### What `register()` may do

- `mergeConfigFrom()` for the package's own config defaults.
- Container bindings (`singleton`, `scoped`, `bind`) and aliases, including container tags.
- Pushing an idempotent entry into one of the core's shared config arrays (`chatom.panels`, `chatom.channel_types`, `chatom.extensions`) — reading the array with `config()->get($key, [])`, adding the package's own entry behind an `array_key_exists`/`in_array` guard, writing it back. Values pushed this way are limited to scalars and fully-qualified class name strings, so the result stays safe under `config:cache`.

Everything else — `loadRoutesFrom`, `loadViewsFrom`, `loadMigrationsFrom`, `loadTranslationsFrom`, route/model bindings, `Gate::policy`/`Gate::define`, `Event::listen`/`Event::subscribe`, `publishes()`/`commands()`, and any real I/O — is deferred to `boot()`.

### The `boot()` order

The core's provider runs a fixed sequence of steps; a feature or extension package instantiates a subset of the same numbered steps rather than inventing its own ordering, so a reader can tell what moved just by the step number regardless of which package they're in.

| Step | What it does | Why it sits there |
| --- | --- | --- |
| 1 | Fail-fast validation of the package's own config (default panel resolves to a real panel-provider class, the default id strategy is a known one, the user resolver implements the right contract) | A misconfigured install should fail with an explicit message at boot, not surface as an opaque exception the first time a consumer sends a message |
| 2 | Force-resolve the panel/channel-type/extension registries so `fromConfig()` runs now, not lazily on first use | An invalid panel, channel type or extension should be caught at boot, not on the first real request in production |
| 3 | `loadMigrationsFrom()` — the package's migrations, registered unconditionally | Must be visible to `artisan migrate` regardless of console context; sits after config validation but before HTTP wiring, since migrations don't depend on routes |
| 4 | Route bindings, the user-resolution middleware alias, `loadRoutesFrom()` | Mounts the REST surface after the schema is guaranteed to exist, before the Gate/event steps that reference it |
| 5 | `Gate::policy()` registrations | Comes after routing, before event subscriptions — authorization is wired before side effects that might depend on it |
| 6 | `Event::subscribe()` / `Event::listen()` for the package's own domain events | Runs after HTTP/Gate wiring, since listeners react to events the send pipeline produces — and that pipeline isn't reachable before routes/policies exist |
| 7 | Exception-rendering registration (mapping domain exceptions to the package's JSON error contract) | The last substantive step — error rendering is a peripheral concern, not business logic |
| 8 | `runningInConsole()` guard: `publishes()` and `commands()` | Publication and command registration only matter in a console context; gating them avoids rebuilding those arrays on every HTTP request |

### Lifecycle-binding discipline

| Binding | When to use it | Example |
| --- | --- | --- |
| `singleton` | State read once from configuration and unchanged for the life of the request/process; recomputing it buys nothing | The panel registry, channel-type registry, extension registry, the manager, the id-strategy resolver, the facade root |
| `scoped` | Per-request/per-job state that would be unsafe to share across requests under Octane or a long-lived queue worker | Not used anywhere in the package today, but reserved for exactly this case — a `singleton` here would leak one request's actor into every subsequent request handled by the same worker process |
| `bind` | A config-swappable contract the consumer must be able to override from their own, later-registered provider | The six repository contracts, the attachment-probe contract, and any driver resolved through the manager — a `singleton` would freeze the *first* resolved implementation even if a later provider tries to override the binding |

Every non-trivial binding (anything beyond a class bound to itself) carries a one-line comment explaining why that particular lifecycle was chosen — written at the moment the binding is added, not retrofitted later.

### Feature flags: three states, not one axis

There is no single "is this feature on" config key. A layer has exactly three observable states:

| State | How it's reached | What the consumer sees |
| --- | --- | --- |
| Layer not installed | Composer never pulled the package | Zero routes, zero migrations, zero commands from that layer; the install command lists it as *available*, not broken |
| Layer installed, but disabled | One of the five `chatom.drivers.*` axes is set to `null`, routing that axis to the core's own null implementation | Routes and migrations exist (the package is physically installed), but the operation runs through a no-op driver — it doesn't fail, it just has no external effect |
| Layer installed and enabled | The package is installed and its driver is configured to a real implementation | Routes, migrations, pipes and events for that layer work end to end |

This is a different axis from a **panel's** own feature flags (`participants`, `reactions`, `attachments`, `pins`, `reads`, `extra_data`, `threads`, `mixed_participants`), which toggle schema and behaviour for *one panel*, not for the whole application — turning off `attachments` on a single panel removes a column and a route for that panel; removing the attachments *package* removes the subsystem for every panel in the app.

## See also

- [Core boundary](./core-boundary) — the domain decisions this physical structure implements.
- [Layer dependency rules](./layering-rules) — the checkable invariants the composer graph and namespace scheme above are held to.
- [Design philosophy](./philosophy) — the compactness and extensibility qualities this structure exists to satisfy.
- [Installation](/guide/installation) — the practical install steps for a consumer application.
- [Panels](/concepts/panels) — the panel mechanism referenced throughout this page.
