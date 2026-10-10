# Chatom: separation by responsibility, API stabilization and schema freeze before 1.0

Date: 2026-10-09, revised 2026-10-10. Baseline: `main` at `1.0.0-rc.1`. The `review/v1-hardening`,
`review/v1-api` and `review/v1-cli` branches were read on 2026-10-10. Paths are relative to `packages/core/src`
unless stated otherwise. Counts come from the tree: lines are `wc -l`, coupling is `use Chatom\…` statements.
This document mirrors the AzGuard architecture review of the same date (section 10 compares the two). It is a
plan with decisions; no code was changed for it.

## 0. Context

Owner positions that frame this review:

1. **Separate by responsibility, not for the sake of packages.** Every boundary is justified by what the code
   answers for, who uses it, why it changes and where its dependencies point. Some code stays core, optional code
   becomes in-package modules, and a separate Composer package exists only for a self-sufficient integration.
2. **Freedom for later decisions.** Any later restructuring moves files. It changes neither the public API nor
   stored data, so the database schema is frozen before 1.0 (section 6).
3. **1.0 does not ship an unstable API.** Everything that would be a break after 1.0 is decided before it
   (section 5).
4. **No feature tiers.** Every module is part of the same open product and is switched on by configuration.

**Short conclusion.** The core is well built: one operation pipeline with receipts, an outbox and audit, spaces
with isolated tables, three-layer API marking with manifests and boundary tests. The weak part is packaging.
rc.1 ships 11 Composer packages and 6 npm packages in lockstep. Most of them fail the test "self-sufficient,
with a purpose outside chatom":

- broadcasting, presence and search (389–646 lines each) are drivers for ports the core already owns;
- attachments, webhooks, poll, voice-message and forum are optional features with no meaning outside chatom,
  and two of them import a third.

**Decision.** 1.0 ships one runtime package `axiomasoft/chatom`:

- a minimal core;
- the three driver packages folded back into core;
- five in-package modules under `packages/core/modules/<name>`, keeping their current namespaces;
- one npm package `@axiomasoft/chatom` with subpath exports per module.

Two separate packages stay: `axiomasoft/chatom-testkit`, a dev-only package whose hard requires are Pest,
PHPUnit and Testbench, and a future Filament admin console. Modules talk only through core contracts. The two
attachment types other modules need move into core `Chatom\Storage`, so no module imports another and there are
no bridges.

**1.0 readiness: not ready.** About 22–30 working days remain, including the work already in progress on the
code branches. Order: schema → stabilization in the current tree → consolidation → 1.0 by the gate in 5.1 →
after 1.0, nothing changes the API or the data.

## 1. Inventory

### 1.1. Size

| Unit | PHP files | PHP lines | JS/TS files | Public PHP types (api / spi call / spi implement) | Own tables (default space) |
|:--|--:|--:|--:|:--|:--|
| core `axiomasoft/chatom` | 690 | 42 854 | 123 | 144 / 93 / 50 | 10 (`core` 9, `audit` 1) |
| forum | 171 | 11 625 | 28 | 2 / 2 / 1 | 15 schema steps, own space |
| testkit | 53 | 4 463 | 1 | 0 / 11 / 6 | — |
| webhooks | 46 | 3 417 | 0 | 2 / 2 / 1 | 2 |
| attachments | 37 | 2 237 | 13 | 3 / 6 / 2 | 1 |
| poll | 13 | 1 467 | 13 | 1 / 2 / 1 | 2 |
| voice-message | 14 | 828 | 13 | 2 / 2 / 2 | — |
| broadcasting | 12 | 646 | 0 | 0 / 2 / 0 | — |
| presence | 8 | 531 | 4 | 0 / 2 / 0 | — |
| search | 6 | 389 | 0 | 0 / 2 / 0 | — |
| full (metapackage) | 0 | 0 | 0 | — | — |

Totals:

- 154 `#[Api]` and 187 `#[Spi]` types;
- 53 core error codes, 46 core exception classes and 18 core event classes;
- 22 artisan commands;
- one 253-line core config with 19 top-level keys, plus five companion config files.

Outward-facing contracts:

- `openapi.json`;
- `json-schema/` and `events/`;
- `nodes.json`;
- `config-schema.json`;
- the broadcast names `chatom.message.created` and `private-chatom.channel.{id}`;
- six npm packages;
- the database schema.

### 1.2. Capabilities by area

| Capability | Where | Lines | Who needs it |
|:--|:--|--:|:--|
| Channels, members, messages, read state | `Channels/`, `Members/`, `Messages/`, `ReadState/` | 10 845 | everyone |
| Rich documents and nodes (codecs, upgrade chains, node actions) | `Documents/` | 3 953 | everyone; custom nodes for plugin authors |
| Reactions, pins, mentions | `Reactions/`, `Pins/`, `Mentions/` | 3 285 | most apps |
| Operation pipeline, receipts, outbox, events, audit | `Operations/`, `Outbox/`, `Events/`, `Audit/` | 5 088 | everyone: the only write path |
| Actors, authorization, capabilities | `Actors/`, `Authorization/`, `Capabilities/` | 1 553 | everyone |
| Spaces, storage, schema (steps, sync, doctor, repair) | `Spaces/`, `Storage/`, `Schema/` | 6 496 | everyone; extra spaces for apps with domain chats |
| Configuration compiler | `Configuration/` | 3 219 | everyone |
| Plugin graph | `Plugins/` | 1 616 | modules and third-party plugins |
| Diagnostics, repair, telemetry | `Diagnostics/`, `Repair/`, `Telemetry/` | 2 570 | operators |
| Realtime ports (broadcast, presence, typing) | `Realtime/` + broadcasting + presence packages | 750 + 1 177 | most apps |
| Message search | `Messages/Contracts/SearchDriver` + search package | 389 | some apps |
| Bot triggers | `Agents/` | 431 | some apps |
| Attachments (upload, storage, sweep) | attachments package | 2 237 | many apps |
| Outgoing webhooks (relay, delivery, egress guard) | webhooks package | 3 417 | integrators |
| Polls, voice messages | poll, voice-message packages | 2 295 | some apps |
| Forum (topics, votes, ranking, tags, moderation) | forum package | 11 625 | community products |
| Contract suites, fixtures, scenario harness | testkit package | 4 463 | plugin authors, CI |

### 1.3. Coupling

Outgoing edges from core modules: the number of other core modules each imports.

| Module | → modules | Comment |
|:--|--:|:--|
| `Attributes`, `Errors` | 0–1 | leaves, as they should be |
| `Actors` | 4 | `Actors\Internal\Http\Middleware` imports `Http\Internal\Contract\HttpError`; acceptable for an adapter |
| `Support` | 4 | **not a leaf:** `Support/Models/Concerns/HasChatomKey.php` imports `Spaces\Internal\SpaceRegistry` and `Configuration\Data\*` |
| `Storage` | 5 | `Storage/Contracts/DriverFactory.php` is the factory contract for all five driver kinds, including search, push, broadcast and presence; it belongs to `Plugins` |
| `Channels`, `Members`, `Pins`, `Reactions`, `ReadState` | 11–15 | expected for domain modules on one pipeline |
| `Operations`, `Plugins` | 17–18 | orchestrators |
| `Configuration` | 20 | the compiler reads every section; expected |
| `Messages` | 22 | the busiest module |

Incoming edges (fan-in): `Attributes` 32, `Spaces` 25, `Support` 23, `Configuration` 21, `Errors` 20, `Actors` 19.

Couplings that block modularity:

| # | Coupling | Where | Why it matters |
|:--|:--|:--|:--|
| C1 | Core enums name feature modules | `Channels/Enums/ChannelAction.php:32-34` (`CreateTopic`, `AcceptAnswer`, `ManageTags`); `Telemetry/Enums/ProjectionCode.php` (`ForumVote`, `ForumRank`, `ForumSearch`, `PollTally`) used by `forum/src/Internal/Repair/*` and `poll/src/Internal/Repair/PollTallyRebuilder.php` | core knows forum and poll; a third-party module cannot register an action or a projection the same way |
| C2 | Module imports module | `forum/src/ForumPlugin.php:7`; `forum/src/Internal/Models/ForumAttachment.php` (`extends Chatom\Attachments\Models\Attachment`); `voice-message` implements `Chatom\Attachments\Contracts\AttachmentProbe` and uses `Enums\AttachmentType` | a bridge between modules; forum breaks when attachments changes a model internal |
| C3 | Event families carry a webhook flag | `Events/EventFamily.php`, `EventFamilyRegistry.php`, `EventEnvelope.php:58` | core knows the webhooks module (tracked by the shrink-only `tests/Arch/core-companion-residue.json`) |
| C4 | Dead SPI hooks | `Spaces/ChatSpaceProvider.php:52,63,71` (`fillMessage`, `presentMessage`, `booted`); `Spaces/Space.php:294` `resource()` | public SPI that runtime never calls; `resource()` is a leftover of a removed admin-panel binding |
| C5 | Leftover extension tooling | `Documents/Internal/Console/MakeExtensionCommand.php`; doctor check `CAP-EXT-010` about `extension_child_storage` | the extension registry was removed; both describe a mechanism that no longer exists |
| C6 | Resources found by Composer package name | `Plugins/Internal/PluginGraphCompiler.php:484` reads `PluginManifest::$package` and `InstalledVersions::getInstallPath()` to locate event schemas | moving a module between packages changes runtime behavior |
| C7 | Webhook commands use core names | `chatom:relay`, `chatom:redrive` live in the webhooks package | the core command namespace is shared with a module |
| C8 | One config file per companion | `chatom-attachments.php`, `chatom-webhooks.php`, `chatom-forum.php`, `chatom-voice-message.php`, `chatom-broadcasting.php` | six files to publish; the module boundary leaks into the app's `config/` |
| C9 | Plan wording in code comments | e.g. a `Slice 5` comment in `core/js/vue/content/defaults.ts`, decision ids in older comments | readers cannot resolve them; the hardening branch removes most |

### 1.4. Defects found in the developer simulations

Three apps were built against the docs: a support chat, a marketplace buyer–seller chat and a back-office team
chat. Status as of 2026-10-10, after the merge into `review/v1-hardening`:

| # | Defect | Status |
|:--|:--|:--|
| R1 | Any member could raise their own role up to owner; in `team` any member could demote the owner; the self check ignored the actor type | fixed on `review/v1-hardening` (`2aea9636`) |
| R2 | `chatom:make-space` wrote plural model keys; runtime read singular keys, so a generated space wrote into the default tables | fixed on `review/v1-hardening` (`22619739`); unknown keys fail in `Space::materialize()` |
| R3 | `EditMessage::$expectedRevision` and `ChangeMemberRole::$expectedRevision` typed `?int = null`, but null is rejected; no member read API exposes the revision | fixed (`223450aa`, `c9fed54b`) |
| R4 | REST member add/remove returned `422 unknown_actor_type` | fixed on `review/v1-api` (`4483a2ad`) |
| R5 | REST `links.next`/`links.prev` carried Laravel's unsigned cursor, which the API refuses | fixed on `review/v1-api` (`9cd939c3`) |
| R6 | Channel create response: `member_count: 0`, early `last_message_at` | fixed (`47294e30`) |
| R7 | Archived channels still accept sends; `frozen` is only set for direct channels | fixed: sends (`9673bcbb`), edits, reactions and pins (`2c128761`) answer `409 channel_archived` |
| R8 | Mentions only from `mention` nodes; the `ParseMentions` regex is dead; mention actor type hard-coded to `user` | fixed (`6ca9c117`, `f639bdf5`) |
| R9 | No public API or command to register webhook endpoints | API fixed (`68e121e5`, `WebhookEndpoints`); no artisan command |
| R10 | `chatom:repair` without `--id` reported zero checked rows | fixed on `review/v1-cli` (`1932ec91`) |
| R11 | Doctor prints ~90 `definition-unverified` notices and internal jargon; `install`/`schema:sync` print raw JSON | fixed (`5421c3bc`, `c0d34209`, `30b604f8`) |
| R12 | `table_names` doc string says "keyed by entity" but takes logical table names; `models` takes singular entities | fixed (`1362758e`) |
| R13 | Calling a space channel without its space reports `NotAMemberException` | partly addressed on `review/v1-cli` (`930fa113`) |
| R14 | REST send silently ignores unknown body fields: `reply_to` instead of `reply_to_id` sends a message that is not a reply | fixed (`f1318403`): unknown body fields are `422` |
| R15 | Renaming or folding a schema step id (`f6c914c1`, `d2da9ed3`) breaks an app that already ran `schema:sync`: `migrate` fails with "the installed package is older than the migration" (the opposite is true), and `schema:sync` leaves the stale published file in place | message fixed (`215ef2ca`): `RetiresSteps` and `retiredStep()` name the replacement step and the recovery; step ids freeze with the schema (S9) |

### 1.5. What is good and must survive

- **Module-first core layout:** `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}`, with the
  implementation under `Internal\`. "Every core file lives in a declared module" is enforced by
  `tests/Arch/ArchitectureGatesTest.php`.
- **Three-layer API marking:**
  - `#[Api]`, `#[Spi(IMPLEMENT|CALL)]`, everything else `Internal`;
  - one `php-api.json` per package;
  - `ApiClassificationTest` and `ApiManifestTest` with negative fixtures;
  - `scripts/bc-check.php` for snapshots.
- **Boundary gates:**
  - layering rules L1–L7 (`docs/architecture/layering-rules.md`): the core never imports a companion; companions
    never import core `Internal`; nobody writes another package's tables; the core alone boots in its own
    `*-core` CI cells;
  - `OwnershipGateTest` for namespaces, commands, config keys and tables;
  - a shrink-only residue ratchet.
- **One write path:** the operation pipeline with idempotency receipts, an outbox in the same transaction,
  audit, and repair with a dry-run digest.
- **Spaces:** isolated table sets with their own id strategy, created by append-only schema steps
  (`SchemaComponent` with `dependsOn()` and `appliesTo()`).
- **Versioned document nodes** with codecs and upgrade chains, and a plugin graph that compiles to an immutable
  artifact and fails fast on unknown names.

Verdict: the architecture is not wrong. Its code boundaries are clean, but its package boundaries do not follow
them.

## 2. Criteria and a decision per area

### 2.1. Three categories

The boundary follows **responsibility**. Size and convenience are not criteria.

| Category | Lives in | Criteria | Mandatory properties |
|:--|:--|:--|:--|
| **Core** | `packages/core/src`, `Chatom\<Module>` | any one of: **K1** without it a write or a decision is wrong or unsafe; **K2** shared language or SPI for ≥ 2 components; **K3** most chat apps need it from day one and it costs nothing unused | knows no module or package by name |
| **In-package module** | `packages/core/modules/<name>/src`, own root `Chatom\<Name>` | all of: **M1** only some apps need it and they enable it explicitly; **M2** it has its own artifacts (tables, config section, routes, commands, nodes, a docs section); **M3** it has no meaning outside chatom | talks to core only through `#[Api]`/`#[Spi]`, events, pipeline stages, nodes and the plugin graph; imports no module; disabled means zero tables, routes, listeners and queries |
| **Separate package** | `packages/<name>`, own Composer name | **P1** self-sufficient with a purpose outside chatom internals: an integration with another product, for that product's users (a Filament console). **P2** dev-only tooling whose *required* dependencies must never reach a production install | uses only `#[Api]`/`#[Spi]`; reaches a module only through core |

Guard against over-engineering:

- A candidate without M2 artifacts that only implements a core concept (another driver, another policy) stays
  in core next to its siblings.
- A module for one class is extra machinery.
- "Not everyone needs it" without M2 is not a module.
- "Needs its own version" is not a package while versions are lockstep.

### 2.2. Decision per area

| Area | Category | Justification | What is wrong today |
|:--|:--|:--|:--|
| Actors, Authorization, Capabilities | core (K1) | who may do what | R1 (fixed on a branch) |
| Channels, Members, Messages, ReadState, Documents | core (K1, K3) | the chat model and its wire format | R3, R6, R7, R8 |
| Reactions, Pins, Mentions | core (K3) | tables exist in every space; per-space feature flags switch them off | — |
| Operations, Outbox, Events, Audit, Errors | core (K1, K2) | single write path; delivery intent | C3 |
| Spaces, Storage, Schema | core (K1, K2) | table ownership and isolation | R2, R12; `DriverFactory` placement |
| Configuration, Plugins | core (K2) | the SPI every module uses | C1, C6 |
| Diagnostics, Repair, Telemetry | core (K1) | safe install and recovery | C5, R11 |
| Realtime ports **and** the Echo/Redis broadcast drivers | core (K3) | most chats are realtime; the drivers implement a core port; no artifacts beyond a config section | separate package for 646 lines |
| Presence and typing stores (cache, Redis) and endpoints | core (K3) | `PresenceStore`, `StartTyping` and the events are already core; the package adds two drivers and two controllers | separate package for 531 lines |
| Database search driver and endpoint | core (K3: free when unused; the driver stays `null` by default) | implements `Messages\Contracts\SearchDriver` | separate package for 389 lines |
| Agents (bot triggers) | core (K2) | SPI for bots; one pipeline stage; no tables or config | — (becomes a module only if it gains artifacts) |
| Notifications, Retention | core (K2) | ports with a null driver | — |
| Generators `chatom:make-space` | core, next to `Spaces` | one generator for one core concept; no module for one command (AzGuard has nine generators and a scaffolder, hence a module) | stub carried a decision id |
| `chatom:make-extension` | **removed** | its mechanism no longer exists | C5 |
| Attachments | **module** `Chatom\Attachments` | upload pipeline, table, routes, sweep command, config (M2) | others import it (C2) |
| The two attachment types other modules use | core `Chatom\Storage` (K2) | `AttachmentProbe` and `AttachmentType` are shared by attachments and voice-message | live in the attachments package |
| Webhooks | **module** `Chatom\Webhooks` | tables, relay, delivery jobs, egress guard, commands (M2) | R9; C7 |
| Poll | **module** `Chatom\Poll` | node, tables, tally rebuilder, JS (M2) | C1 (`PollTally`) |
| Voice message | **module** `Chatom\VoiceMessage` | node, probe, JS (M2); `ffprobe` is optional at runtime | C2 |
| Forum | **module** `Chatom\Forum` | own space, 15 schema steps, routes, ranking, JS (M2); no meaning outside chatom (M3) | C1, C2 |
| Testkit | **package** `axiomasoft/chatom-testkit` (P2) | contract suites extend PHPUnit/Testbench; Pest, PHPUnit and Testbench are hard requires | — |
| `full` | **removed** | nothing to bundle once modules live in one package | — |
| Admin console | **package** `axiomasoft/chatom-filament` (P1), future | Filament integration for Filament users | not started |

### 2.3. What changed compared with rc.1 and the first draft

| Before | Why it was wrong | Now |
|:--|:--|:--|
| 10 runtime packages in lockstep, plus a metapackage | most fail P1; lockstep versioning shows they are one product | one runtime package with five modules |
| broadcasting, presence, search as packages | driver implementations without artifacts | core, next to the null drivers |
| "a package may exist for its own dependency or release cycle" | allowed packages that are meaningless without chatom | P1 only; P2 only for dev tooling with test-framework requires |
| forum and voice-message require attachments | module-to-module dependency | shared types in core `Chatom\Storage`; per-space attachment table via the space model map |
| per-companion config files | the boundary leaks into the app | one `config/chatom.php`; one section per module |
| first draft: open questions on consolidation, forum, npm, vocabulary, archive, mentions | the owner asked for decisions | decided in 2.5 |

### 2.4. The minimal core a newcomer learns

`composer require axiomasoft/chatom` → `php artisan chatom:install` → implement `Actor` on the user model →
`Chatom::channels()->create()`, `members()->add()`, `messages()->send()`, `history()`.

Words to learn: space, channel, member, message, actor, grant, document. Realtime works with the configured
broadcast driver and is null by default. Modules, extra spaces, custom nodes, pipelines and repair are "advanced
use". Correctness is never optional: receipts, revision checks, the outbox and space isolation are always on.

### 2.5. Decisions taken in this review

| # | Question | Decision | Justification |
|:--|:--|:--|:--|
| D1 | Consolidate packages before 1.0? | **Yes.** One runtime package, five in-package modules, drivers in core, `full` removed | Composer names are public API: merging after 1.0 breaks every `composer.json`, and splitting later is cheap (3.5). rc.1 is unpublished (Packagist and npm return 404), so the change costs nothing now. Lockstep versions already treat the packages as one product |
| D2 | Forum: module or package? | **Module** `Chatom\Forum` | Fails P1: it has no purpose outside chatom and integrates no other product. Size is not a criterion. It stays extractable after 1.0 by 3.5 if it ever gains its own audience and release cadence |
| D3 | npm packages | **One package** `@axiomasoft/chatom` with subpath exports `./attachments/{vue,react}`, `./poll/{vue,react}`, `./voice-message/{vue,react}`, `./forum`, `./forum/vue`, plus `./`, `./vue`, `./react`, `./widget` as today. `@axiomasoft/chatom-testkit` stays separate (dev) | Same rule as Composer. The core client already ships the attachments upload API (`core/js/core/client.ts:113`). Peer dependencies are identical (`vue`, `react`, `react-dom`, optional). Subpath exports are tree-shaken, so an unused module costs nothing. One version removes peer-range skew between companions. npm is unpublished, so renaming is free now |
| D4 | Where does the shared attachment vocabulary live? | **Core `Chatom\Storage`:** `Chatom\Storage\Contracts\AttachmentProbe` (SPI implement) and `Chatom\Storage\Enums\AttachmentType`. The module keeps `Chatom\Attachments` for upload, model, table, routes and sweep | `Storage` already owns `StorageDriver`, so file-level vocabulary belongs there. PSR-4 longest-prefix forbids a core part under the module's root `Chatom\Attachments`. Only the two types another module imports move. Per-space attachment tables come from the space model map (entity `attachment`, declared by the module), so `ForumAttachment` disappears |
| D5 | Archived channel and send | **An archived channel rejects sends**, edits, reactions and pins with error code `channel_archived` (category conflict, `409`, like `frozen`). Reading, read receipts, unarchive and delete still work. No separate public freeze; `frozen` stays internal to direct channels | Archive means "closed conversation". Accepting writes into a hidden channel creates unread state nobody can see. One code per state keeps clients simple |
| D6 | Mention parsing | **Structured nodes only.** The dead `ParseMentions` regex is removed. The mention node carries the actor: attrs `actorType` and `actorId`. A document upgrade step maps v1 `userId` to `actorId` with `actorType` = `chatom.actors.default_type` | Plain-text parsing is ambiguous (names, ids, e-mails) and locale-dependent. Editors already produce nodes. Actor types other than `user` (bots, agents) need a type on the node |
| D7 | Module configuration | **Sections of `config/chatom.php`:** `chatom.modules` (allow-list) and `chatom.<module>.*` (settings). The companion files are removed | One published file; the ownership gate already owns config keys per module |
| D8 | Testkit | **Separate dev package** (P2). Fakes that need no test framework stay in core | Contract suites extend PHPUnit `TestCase` and Testbench; putting them in the runtime package would pull test frameworks into production |

## 3. Target structure

### 3.1. Packages and modules

| Unit | Kind | Composer / npm | Contents |
|:--|:--|:--|:--|
| core | package | `axiomasoft/chatom`, `@axiomasoft/chatom` | `src/` core; `modules/<name>/` modules; `js/` client with subpath exports |
| testkit | package (P2) | `axiomasoft/chatom-testkit`, `@axiomasoft/chatom-testkit` | contract suites, scenario harness, JS fixtures |
| filament console | package (P1), after 1.0 | `axiomasoft/chatom-filament` | admin UI for Filament users |

### 3.2. Directory tree and PSR-4

```text
packages/core/
├── composer.json            # psr-4 below; one ServiceProvider
├── src/                     # Chatom\  (core, module-first as today)
│   ├── Realtime/Internal/Drivers/{Echo,Redis}/   # ← packages/broadcasting
│   ├── Realtime/Internal/Presence/{Cache,Redis}/ # ← packages/presence
│   ├── Messages/Internal/Search/Database/        # ← packages/search
│   ├── Storage/Contracts/AttachmentProbe.php     # ← packages/attachments (D4)
│   ├── Storage/Enums/AttachmentType.php          # ← packages/attachments (D4)
│   └── Plugins/Contracts/DriverFactory.php       # ← Storage/Contracts
├── modules/
│   ├── attachments/{src,database,routes,resources,docs,tests}   # Chatom\Attachments\
│   ├── webhooks/{src,database,docs,tests}                       # Chatom\Webhooks\
│   ├── poll/{src,database,resources,docs,tests}                 # Chatom\Poll\
│   ├── voice-message/{src,resources,docs,tests}                 # Chatom\VoiceMessage\
│   └── forum/{src,database,routes,resources,docs,tests}         # Chatom\Forum\
├── js/
│   ├── core/ vue/ react/ widget/
│   └── modules/{attachments,poll,voice-message,forum}/          # subpath exports (D3)
├── php-api.json             # one manifest; module entries keep their namespaces
└── tests/
packages/testkit/            # unchanged
```

```json
"autoload": { "psr-4": {
  "Chatom\\": "src/",
  "Chatom\\Attachments\\": "modules/attachments/src/",
  "Chatom\\Webhooks\\": "modules/webhooks/src/",
  "Chatom\\Poll\\": "modules/poll/src/",
  "Chatom\\VoiceMessage\\": "modules/voice-message/src/",
  "Chatom\\Forum\\": "modules/forum/src/"
} }
```

Module namespaces do not change, so `#[Api]` type names stay the same. A future extraction keeps them too.
No core directory may be named `Attachments`, `Webhooks`, `Poll`, `VoiceMessage` or `Forum`; an arch test
enforces this (A5).

### 3.3. Registration and enabling

- One `ChatomServiceProvider` registers core and calls `ModuleRegistry::boot()` for the names in
  `config('chatom.modules')`. The default is `[]`; `chatom:install --modules=attachments,poll` writes the list.
- Each module has one `<Name>Module` class implementing the core SPI `Chatom\Plugins\Contracts\Module`. The
  class returns a `PluginManifest` with:
  - `id` `chatom.<name>`;
  - `requires`, a list of core capabilities and never module ids;
  - `resources`, a path map that replaces the package lookup of C6;
  - schema components, routes, commands, nodes, pipeline stages, projections and action keys.
- A disabled module registers nothing: no routes, listeners, scheduled tasks, tables or config validation.
- **Migrations:** module tables are schema components like core tables, created by `chatom:schema:sync` for
  every space whose `appliesTo()` accepts them. Each module component's `appliesTo()` reads
  `featureEnabled('<module>')`. No `loadMigrationsFrom` per module, no published migration files, one engine.
- Third-party plugins use the same `Module` SPI from their own package.

### 3.4. Move map

| From | To | Note |
|:--|:--|:--|
| `packages/broadcasting/src/*` (`Chatom\Broadcasting\Internal\*`) | `Chatom\Realtime\Internal\Drivers\*` | internal only; config `chatom-broadcasting.*` → `chatom.broadcast.*` |
| `packages/presence/src/*` | `Chatom\Realtime\Internal\Presence\*`, `Chatom\Http\Internal\Presence\*` | internal only; endpoints unchanged |
| `packages/search/src/*` | `Chatom\Messages\Internal\Search\Database\*` | internal only; default driver stays `null` |
| `Chatom\Attachments\Contracts\AttachmentProbe` | `Chatom\Storage\Contracts\AttachmentProbe` | SPI rename, before 1.0, no alias |
| `Chatom\Attachments\Enums\AttachmentType` | `Chatom\Storage\Enums\AttachmentType` | API rename, before 1.0, no alias |
| `Chatom\Forum\Internal\Models\ForumAttachment` | deleted | space model map `attachment` → `Chatom\Attachments\Models\Attachment` per space |
| `packages/{attachments,webhooks,poll,voice-message,forum}` | `packages/core/modules/<name>` | namespaces unchanged |
| `packages/full` | deleted | — |
| `Storage\Contracts\DriverFactory` | `Plugins\Contracts\DriverFactory` | SPI rename before 1.0 |
| `Support\Models\Concerns\HasChatomKey`, `HasChatomSpace` | `Spaces\Models\Concerns\*` | `Support` becomes a leaf |
| `ChannelAction::{CreateTopic,AcceptAnswer,ManageTags}` | forum action keys `forum.topic.create`, `forum.answer.accept`, `forum.tags.manage` registered via the manifest | core `ChannelAction` keeps chat actions only |
| `ProjectionCode::{ForumVote,ForumRank,ForumSearch,PollTally}` | projection keys `forum.vote`, `forum.rank`, `forum.search`, `poll.tally` registered via the manifest | same mechanism for third-party modules |
| `EventFamily` webhook flag | webhooks module declares exposed families through an event-subscriber SPI | C3; residue ratchet reaches zero |
| `chatom:relay`, `chatom:redrive` | `chatom:webhooks:relay`, `chatom:webhooks:redrive` | C7 |
| `chatom:make-extension`, check `CAP-EXT-010` | deleted | C5 |
| `ChatSpaceProvider::{fillMessage,presentMessage,booted}`, `Space::resource()` | deleted, or wired and tested | C4 |
| `packages/*/js` (npm companions) | `packages/core/js/modules/*` | D3 |
| companion config files | sections of `config/chatom.php` | D7 |

### 3.5. Extracting a module after 1.0

If a module later gains a reason for its own package (P1):

- Move `modules/<name>` to `packages/<name>` with the same namespace and the same `Module` class.
- The core package requires nothing new; the new package requires core.
- The schema component ids, tables and wire contracts stay the same, so stored data and the public API do not
  change.
- The only visible change is one `composer require` line. Write it up in the upgrade guide.

## 4. Interaction without bridges

### 4.1. Rules

1. **Module ↔ core:** only through `#[Api]` and `#[Spi]` types, events, pipeline stages, document nodes,
   schema components and the plugin graph.
2. **Module ↔ module:** never. When two modules need the same type, the type moves into core (D4). When one
   module reacts to another, it listens to a core event that both use.
3. **Package ↔ module:** through core only. Chatom has no bridges. If a future package such as the Filament
   console needs module screens, the **module** ships an optional `Filament/` directory, guarded by
   `class_exists`, that implements the package's SPI. The package never imports the module.
4. **Core ↔ module:** core never names a module: no enum case, no flag, no class name, no package name. The
   residue ratchet and A3 enforce this.

### 4.2. What core must provide for this

| Need | Core SPI |
|:--|:--|
| A module adds its own action keys and policy checks | `Authorization\Contracts\ActionRegistry` (keys `<module>.<action>`) |
| A module adds its own projections and rebuilders | `Repair\Contracts\ProjectionRegistry` (keys `<module>.<name>`) |
| A module exposes event families to outgoing delivery | `Events\Contracts\EventSubscriber` with a family filter |
| A module declares per-space tables | `Schema\SchemaComponent::appliesTo()` with `featureEnabled()` |
| A module locates its resources | `PluginManifest::$resources` |
| A module stores files | `Storage\Contracts\StorageDriver`, `AttachmentProbe`, `AttachmentType` |

### 4.3. The pairs that are coupled today

| Pair | Today | Target |
|:--|:--|:--|
| forum → attachments | `extends Attachment`, imports `AttachmentsPlugin` | forum declares the space entity `attachment`; it uses core `AttachmentType`; at runtime it needs the attachments module only if a forum topic carries files, and it checks `Chatom::modules()->enabled('attachments')` |
| voice-message → attachments | implements `Chatom\Attachments\Contracts\AttachmentProbe` | implements `Chatom\Storage\Contracts\AttachmentProbe` |
| core → forum, poll | enum cases | registry keys |
| core → webhooks | event family flag | subscriber SPI |

### 4.4. Diagram

```mermaid
graph TD
  subgraph core[axiomasoft/chatom core]
    API[Api / Spi contracts]
    PIPE[Operation pipeline]
    EV[Events + Outbox]
    SCH[Schema + Spaces]
    PG[Plugin graph]
    ST[Storage: AttachmentProbe, AttachmentType]
  end
  ATT[module attachments] --> API & ST & SCH & PG
  WH[module webhooks] --> EV & PG & SCH
  POLL[module poll] --> PIPE & PG & SCH
  VM[module voice-message] --> ST & PG
  FOR[module forum] --> API & PIPE & SCH & ST & PG
  TK[package testkit] --> API
  FIL[package filament, after 1.0] --> API
```

No arrow runs between modules, and none points from core to a module.

## 5. What to do before 1.0

Days are working days for one developer who knows the code. "Breaks" says what changes for an rc.1 adopter.

### P0: blocks 1.0 (API, schema or security)

| # | What | Now | Why it blocks | Proposal | Days | Risk | Breaks | Status |
|:--|:--|:--|:--|:--|--:|:--|:--|:--|
| 1 | Role escalation (R1) | any member raises own role | security | rank rules, `changeMemberRole(…, MemberRole $role)` | 1 | low | SPI signature | done on hardening |
| 2 | Schema freeze (section 6) | S3, S4, S6–S9 open | data change after 1.0 is a break | apply 6.4, add snapshot test | 3–4 | medium | tables | done for 0.x except S9's committed `schema-1.0.json` (see 6.4) |
| 3 | Package consolidation (D1, D3) | 11 Composer + 6 npm | names are public API | move map 3.4 | 4–5 | medium | `composer.json`, npm imports, config keys | open |
| 4 | Core names modules (C1, C3) | enum cases, flag | a third-party module cannot do what forum does | registries 4.2 | 2–3 | medium | enum cases removed | C1 done (`bbd8e12d`, `a21ff417`); C3 webhook flag open |
| 5 | Shared attachment vocabulary (D4, C2) | module imports module | bridges forbidden | move two types; per-space model map | 1–2 | low | two type names | open |
| 6 | Archive semantics (D5, R7) | sends accepted | behavior is part of the contract | `channel_archived` 409 | 1 | low | behavior | done (`9673bcbb`, `2c128761`) |
| 7 | Mention node actor (D6, R8) | `userId` only | node schema is wire format | `actorType`/`actorId` + upgrade step | 1–2 | low | node attrs (upgraded) | done (`6ca9c117`, `f639bdf5`) |
| 8 | Revision contract (R3) | nullable params that reject null; no revision in member reads | SPI shape | make revision required or optional-and-honored; expose `revision` in member reads | 1 | low | parameter type | done (`223450aa`, `c9fed54b`) |
| 9 | Dead SPI and tooling (C4, C5) | public, never called | an SPI kept is an SPI promised | delete or wire | 0.5 | low | SPI removal | done (`3b497bc8`, `81daa30e`) |
| 10 | Webhook endpoint API (R9) | only direct model writes | integrators would write tables | `Chatom::webhooks()->endpoints()` + command | 1–2 | low | addition | API done (`68e121e5`); command open |
| 11 | Model-map keys (R2, R12) | silent wrong table on unknown key | data in wrong table | validate keys at boot; one vocabulary in docs | 0.5 | low | invalid config fails | done (`22619739`, `1362758e`) |
| 12 | REST member and cursor defects (R4, R5) | 422 | public HTTP contract | fixed | — | — | — | done on api |

### P1: before 1.0, does not change contracts

| # | What | Proposal | Days | Status |
|:--|:--|:--|--:|:--|
| 13 | `DriverFactory` → `Plugins`; `HasChatomKey` → `Spaces` (Support a leaf) | moves + arch test | 0.5 | open |
| 14 | `PluginManifest::$resources` (C6) | replace package lookup | 0.5 | open |
| 15 | Webhook command names (C7) | rename, keep old names as hidden aliases until 1.0 | 0.25 | open |
| 16 | One config file (D7) | sections, `chatom.modules` | 1 | open |
| 17 | Channel create response (R6) | return counts and timestamps after commit | 0.5 | done (`47294e30`) |
| 18 | Space errors (R13) | `space_required` instead of `NotAMemberException` | 0.5 | partly done |
| 19 | Operator output (R11) | human-readable install/sync/doctor, `--json` for machines | 1–2 | done (`5421c3bc`, `c0d34209`, `30b604f8`, `1932ec91`) |
| 20 | Arch rules A1–A16 as tests | 9.3 | 2 | open |

### P2: after 1.0 is acceptable

| # | What | Note |
|:--|:--|:--|
| 21 | Filament console package | P1 package; module screens via optional `Filament/` directories |
| 22 | Search drivers beyond database | implement `SearchDriver` |
| 23 | Extract a module | only by 3.5 and only with a P1 reason |

**Total remaining:** about 13–17 days after `review/v1-hardening`: P0 about 7–10 (consolidation 4–5, attachment
vocabulary 1–2, C3 flag 1, webhook endpoint command and `schema-1.0.json` 1), P1 about 5–7 (13–16, 18, 20). Done items
are excluded.

### 5.1. Release gate for 1.0

1. Every P0 item is done, or it is written down as a deliberate, documented exception.
2. The schema snapshot test is green and `schema-1.0.json` is committed.
3. `php-api.json` and `bc-check` are green. Every type is `#[Api]`, `#[Spi]` or `Internal`; there is no
   unmarked public type.
4. Arch tests A1–A16 are green. The residue ratchet is empty.
5. CI includes core-only cells and an all-modules cell. Each module also has an "enabled alone" cell.
6. `composer docs:check`, the docs claim gate and the developer simulation are green.
7. The upgrade guide covers every break since 0.5.0.

### 5.2. Readiness today

| Gate item | State |
|:--|:--|
| P0 | 9 of 12 done on `review/v1-hardening` (1, 2 for 0.x, 6–9, 11, 12; 10 without a command); open: 3 consolidation, 4 (C3 flag), 5 attachment vocabulary |
| Schema snapshot | covered for 0.x by two generated gates (default-space migrations and `data-model.md`, both `--check`); the committed `schema-1.0.json` with step ids of every space is still missing |
| API manifests, bc-check | present and green |
| Arch tests | L1–L7 present; A3–A16 partly |
| CI cells | core-only present; per-module cells missing |
| Docs gates | green on `review/v1-hardening` |

## 6. Database schema before 1.0

### 6.1. Principles

- Tables are `{space}_{logical}`. Each space has the same core table set plus the module tables its
  `appliesTo()` accepts.
- Schema steps are append-only, and each `SchemaComponent` has a stable `id`. A step that has already run is
  never edited.
- Foreign keys are allowed **inside one space** only: a module table may reference the core `messages` and
  `channels` of the same space. There are no cross-space FKs and no FKs into the host app's tables (actors are
  `type` + `id`).
- No column encodes a module or package name. Module tables carry the module's logical prefix (`poll_*`,
  `forum_*`, `webhook_*`, `attachments`).

### 6.2. Why extraction does not touch the schema

A module's tables belong to its schema component, not to a Composer package. Component ids (`chatom.poll`,
`chatom.forum`, …), logical names and step order stay the same whether the code lives under
`modules/<name>` or `packages/<name>`. So a move needs no migration.

### 6.3. Inventory per space

Core (`CoreSchemaComponent`): `space_state`, `channels`, `members`, `messages`, `reactions`, `pins`, `mentions`,
`receipts`, `outbox`, plus the `audit` table. Read state lives on `members`. Modules: `attachments`;
`webhook_endpoints`, `webhook_deliveries`; `poll_extensions` (renamed `polls` on `review/v1-hardening`),
`poll_votes`; forum tables in its own space.

### 6.4. Changes before the freeze

| # | Change | Status |
|:--|:--|:--|
| S1 | Member role check and rank data | done on hardening |
| S2 | Canonical bigint id spelling | done on hardening (`80a2c747`) |
| S3 | Drop `members.notifications` (unused; notifications are a port) | **kept by decision:** the offline-notify filter and `MemberView` read it; `members.unread_count` dropped instead (`0211bde9`) |
| S4 | Rename `user_*` actor columns to `actor_type`/`actor_id` everywhere | done (`7962a249`) |
| S5 | Reference validation for `reply_to`/`parent` (`core.validate-references`) | done on hardening (`48ac81d7`) |
| S6 | Module tables per space via `appliesTo()`; remove `loadMigrationsFrom` | `appliesTo()` done; **`loadMigrationsFrom` kept by decision:** the shipped default-space migrations are generated from the same steps and gated by `generate-schema-migrations.php --check`, so they change no schema; removing them only adds a `schema:sync` step to every install. Revisit with consolidation (P0-3) |
| S7 | Model-map key validation (R2, R12) | done (`22619739`) |
| S8 | `channel_archived` state needs no column (uses `archived_at`) | no schema change |
| S9 | Schema snapshot test: generated DDL per space compared with `schema-1.0.json`, including step ids (R15) | partly: steps folded into V1 (`d2da9ed3`), `polls` (`f6c914c1`); default-space DDL and step ids are pinned by the generated migrations, all tables by `data-model.md` (`--check`); forum step ids and the 1.0 file remain for the release gate |

### 6.5. Evolution after 1.0

- New tables and nullable columns are added by new steps. That is a minor release.
- Renames and drops need a deprecation cycle and a major release.
- A document node changes through codec upgrade chains, never through a data migration.

## 7. Order of work

1. **Schema (P0-2):** S3, S4, S6, S7, then the snapshot test S9. Done first because every later move must pass it.
2. **Stabilization in the current tree:** P0-4 to P0-11, P1-13/14/17/18. They are small, independent and
   reviewable while the packages still exist.
3. **Consolidation (P0-3, P1-15/16):** one move per module, each in its own commit with green gates. Order:
   search, presence, broadcasting (drivers into core); attachments (with D4); voice-message; poll; webhooks;
   forum; npm last.
4. **Rules as tests (P1-20)**, then the operator output (P1-19).
5. **Gate 5.1**, upgrade guide, developer simulation, 1.0.

## 8. Layers

```mermaid
graph TD
  HTTP[Http / Console adapters] --> FACADE[Chatom facade + Api services]
  FACADE --> PIPE[Operations pipeline]
  PIPE --> DOMAIN[Channels, Members, Messages, Documents, ...]
  DOMAIN --> SPACES[Spaces, Storage, Schema]
  SPACES --> SUPPORT[Support, Attributes, Errors]
  MOD[modules] -. Api/Spi only .-> FACADE
  MOD -. Spi .-> PIPE
```

| Violation today | Rule | Fix |
|:--|:--|:--|
| `Support` imports `Spaces` and `Configuration` | lower layer imports upper | P1-13 |
| `Storage` contract names search, push, broadcast and presence | storage knows every driver kind | P1-13 |
| `Actors` middleware imports `Http` | adapter inside a domain module | accept: the middleware is an adapter; move it to `Http\Internal` if it grows |
| core enums name modules | core knows modules | P0-4 |

## 9. Rules that keep the architecture from degrading

### 9.1. Principles

1. Responsibility decides boundaries; size never does.
2. Core is complete and safe without any module.
3. One write path: every state change is an operation through the pipeline.
4. Everything public is marked, and everything marked is promised.
5. Data is frozen before code; code moves never move data.
6. A rule without a test is a wish.

### 9.2. Markers

| Marker | Meaning | Who may break it |
|:--|:--|:--|
| `#[Api]` | apps call or read it | major release only |
| `#[Spi(CALL)]` | plugins and modules call it | major release only |
| `#[Spi(IMPLEMENT)]` | plugins and modules implement it; adding a method is a break | major release only |
| `Internal` (namespace or unmarked) | nobody outside the package | any release |

### 9.3. Rules

| # | Rule | Enforced by |
|:--|:--|:--|
| A1 | Every core file lives in a declared module | `ArchitectureGatesTest` (exists) |
| A2 | Every public type is `#[Api]`, `#[Spi]` or under `Internal` | `ApiClassificationTest` (exists) |
| A3 | Core imports no module namespace and names no module in enums, strings or flags | extend `CoreCompanionResidueTest`, ratchet to zero |
| A4 | A module imports no other module | new arch test over `modules/*/src` |
| A5 | No core directory uses a module root name | new arch test |
| A6 | Modules import core `#[Api]`/`#[Spi]` types only | `PackageBoundaryTest` (extend to modules) |
| A7 | `Support`, `Attributes`, `Errors` import no other core module | new arch test |
| A8 | Writes go through the pipeline; no `->save()`/`DB::table()` writes outside `Internal\Persistence` and repair | arch test |
| A9 | Schema steps are append-only; the snapshot matches `schema-1.0.json` | snapshot test (S9) |
| A10 | Tables are owned by exactly one component; no component writes another's tables | `OwnershipGateTest` (exists) |
| A11 | A disabled module registers no route, listener, command or table | per-module boot test |
| A12 | Error codes are unique and documented; `errors.md` is generated | docs gate (exists) |
| A13 | Config keys are owned by one module and present in `config-schema.json` | `OwnershipGateTest` + docs gate |
| A14 | `php-api.json` changes need a reviewed snapshot update; `bc-check` blocks removals | CI (exists) |
| A15 | No plan ids, slice numbers or decision ids in code, docs or scripts | docs claim gate + `rg` check |
| A16 | Ratchets only shrink: residue, `definition-unverified` notices, unmarked types | ratchet files with shrink-only tests |

### 9.4. Where does new code go?

1. Does a write or decision become wrong without it, or do ≥ 2 components share it, or does nearly every chat
   need it at no cost? → **core**, in the module that owns the concept.
2. Does only some apps need it, with its own tables, routes, config or nodes, and no meaning outside chatom?
   → **in-package module**.
3. Is it self-sufficient with a purpose outside chatom (an integration with another product), or dev-only with
   test-framework requires? → **separate package**.
4. Two modules need the same type? → the type moves to core.
5. Not sure? → core `Internal`, unmarked. Promote it later; demotion is a break.

### 9.5. Process

- An ADR (`docs/architecture/adr/`) for every new module, package, SPI or schema component.
- Deprecation after 1.0: mark `@deprecated` with the replacement, keep a `class_alias` or forwarding method for
  one minor release at least, remove in the next major.
- API budget: a PR that adds `#[Api]`/`#[Spi]` types states why. The manifest diff is reviewed like a schema diff.

### 9.6. PR checklist

- [ ] New code placed by 9.4; no module imports another module.
- [ ] Public types marked; `php-api.json` updated and explained.
- [ ] Schema changes are new steps only; snapshot updated with reason.
- [ ] Error codes, config keys and events documented; `composer docs:check` green.
- [ ] No plan ids in code, comments, docs or scripts.

## 10. Ecosystem consistency with AzGuard

| Topic | AzGuard | Chatom | Same? |
|:--|:--|:--|:--|
| Categories core / in-package module / separate package | yes, K/M/P criteria | yes, same criteria | same |
| Module location | `packages/core/modules/<name>/src` | same | same |
| Module ↔ module | never | never | same |
| Bridges | allowed, owned by the package, in `Bridges\<Module>` | none: shared types move to core; future console gets module-side optional directories | deviation: chatom has no package that needs module internals today; keeping zero bridges is simpler |
| Module enabling | per panel plugin | `chatom.modules` allow-list | deviation: chatom has no panel; config is the host app's only switch |
| Module migrations | published by tag | schema components synced per space | deviation: chatom tables exist per space; publishing one file per space would not scale |
| Foreign keys | none | intra-space only | deviation: chat integrity (messages → channels) is checked by the database; spaces stay independent |
| Test kit | stays in core (no Pest deps) | separate dev package | deviation: chatom's suites hard-require Pest, PHPUnit and Testbench (P2) |
| Generators | module with nine generators | one command in `Spaces` | deviation: one generator does not justify a module |
| API markers and manifests | `#[Api]`/`#[Spi]`, manifest per package | same | same |
| Ratchets | shrink-only | shrink-only | same |
| Plugin id prefix | `azguard/` | `chatom.` | naming follows each product's existing ids; not worth a break |
| Table prefix | `azg_` | `{space}_` | chatom's prefix is the space, by design |
| ADRs | `docs/adr` | `docs/architecture/adr` | path differs; content format the same |
| Schema frozen before 1.0, extraction changes neither schema nor API | yes | yes | same |

Shared conventions to keep aligned:

- Conventional Commits.
- Markers and manifest format.
- The 9.4 decision tree.
- Deprecation with `class_alias`.
- No feature tiers.
- No plan ids in shipped artifacts.

## 11. Decisions recorded

D1–D8 in 2.5 replace the open questions of the first draft. Remaining points for the reviewer:

- Ревьюеру: P0-6 (D5) changes runtime behavior that rc.1 adopters may rely on; the upgrade guide must say so.
- Ревьюеру: the 22–30 day estimate assumes the code branches land as reviewed on 2026-10-10.
