# Chatom: modular architecture, API stabilization and schema freeze before 1.0

Date: 2026-10-09. Baseline: `main` at `1.0.0-rc.1` (lockstep monorepo, 11 Composer packages). Companion
document: AzGuard `audits/2026-10-09-architecture-modularization.md`. Section 10 checks this document against it.

Reading guide: "Нужно обсудить:" marks open decisions for the owner. "Ревьюеру:" marks claims the reviewer
should re-check. Code findings F*/S* come from the docs developer simulations of the same day; the
`review/v1-docs` branch report lists them in full.

## 0. Context and conclusion

Chatom already splits its code along clean lines: core modules `Chatom\<Module>\{Contracts,Data,Enums,Events,
Exceptions,Models,Internal}`, `#[Api]`/`#[Spi]` markers, one `php-api.json` manifest per package and Pest gates
for boundaries. The weak part is the **packaging decision**, not the code. Ten runtime packages are published
in lockstep, and most of them fail the test "self-sufficient, with a purpose outside chatom":

- `broadcasting`, `presence` and `search` are 389–646 lines each. They are drivers for ports the core already
  owns (`BroadcastDriver`, `PresenceStore`, `SearchDriver`) plus one or two controllers.
- `attachments`, `webhooks`, `poll`, `voice-message` and `forum` are real optional features with their own tables
  and configuration. They have no meaning outside chatom, though, and two of them (`forum`, `voice-message`)
  import a third (`attachments`) directly.
- `full` is a metapackage that exists only because of the split.

**Recommendation.** Ship 1.0 as one runtime package, `axiomasoft/chatom`, structured like this:

- a minimal core;
- the three driver packages folded back into core next to the null drivers;
- five **in-package modules** under `packages/core/modules/<name>/src`, keeping their current namespaces
  (`Chatom\Attachments`, `Chatom\Webhooks`, `Chatom\Poll`, `Chatom\VoiceMessage`, `Chatom\Forum`), enabled
  explicitly in config.

Two separate packages stay justified: `axiomasoft/chatom-testkit`, whose hard dependencies are Pest, PHPUnit and
Testbench, and the planned Filament admin console. Modules talk only through core contracts. The shared
attachment vocabulary moves into core, so no module imports another.

Package names are part of the public contract. Merging packages after 1.0 would break every `composer.json`, so
the consolidation belongs **before** 1.0. A physical split after 1.0 stays cheap: same namespace, same tables,
same plugin id (sections 3.5, 7).

**1.0 readiness: not ready, roughly 15–18 working days away.** The type-level API discipline is good. The
blockers are one security defect in role changes (S1), the space model-map contract (F7), typed-but-rejected
command fields (F12), core enums that name feature modules (F15), and a schema that still carries pre-1.0
churn and unused columns (section 6).

## 1. Inventory

### 1.1. Size and surface

| Package | PHP files | PHP lines | JS/TS files | Requires (chatom) | Manifest types (api / spi-call / spi-implement) | Own tables |
|:--|--:|--:|--:|:--|:--|:--|
| core `axiomasoft/chatom` | 690 | 42 854 | 123 | — | 144 / 93 / 50 | 10 (`core`, `audit` components) |
| forum | 171 | 11 625 | 28 | core, attachments | 2 / 2 / 1 | 15 schema steps (forum space) |
| testkit | 53 | 4 463 | 1 | core | 0 / 11 / 6 | — |
| webhooks | 46 | 3 417 | 0 | core | 2 / 2 / 1 | 2 (+1 alter step) |
| attachments | 37 | 2 237 | 13 | core | 3 / 6 / 2 | 1 |
| poll | 13 | 1 467 | 13 | core | 1 / 2 / 1 | 2 |
| voice-message | 14 | 828 | 13 | core, attachments | 2 / 2 / 2 | — |
| broadcasting | 12 | 646 | 0 | core | 0 / 2 / 0 | — |
| presence | 8 | 531 | 4 | core | 0 / 2 / 0 | — |
| search | 6 | 389 | 0 | core | 0 / 2 / 0 | — |
| full (metapackage) | 0 | 0 | 0 | core, attachments, presence, webhooks, broadcasting | — | — |

The largest core modules are Messages (5.5k lines), Schema (4.3k), Operations (4.0k), Documents (4.0k),
Channels (3.7k) and Configuration (3.2k). Ports without an implementation of their own (`Notifications`,
`Retention`) are 18–84 lines each.

Public contract surfaces besides PHP:

- `openapi.json` (REST);
- `json-schema/` and `events/` (wire and webhook payloads);
- `nodes.json` (document nodes);
- `config-schema.json`;
- the broadcast channel and event names;
- six npm packages;
- the database schema.

### 1.2. Coupling and leaks

| # | Leak | Where | Why it matters |
|:--|:--|:--|:--|
| 1 | Core enums name feature modules | `Channels/Enums/ChannelAction.php:32-34` (`CreateTopic`, `AcceptAnswer`, `ManageTags`); `Telemetry/Enums/ProjectionCode.php:24-27` (`PRJ-FORUM-*`, `PRJ-POLL-TALLY`) | core knows forum and poll; a third-party module cannot add actions the same way (F15) |
| 2 | Module imports module | `forum/src/ForumPlugin.php:7`, `forum/src/Internal/Models/ForumAttachment.php` (`extends Attachments\Models\Attachment`); `voice-message` implements `Chatom\Attachments\Contracts\AttachmentProbe` | a bridge between modules; forum and voice-message break when attachments changes its internals |
| 3 | Event families carry a webhook flag | `Events/EventFamily.php`, `EventFamilyRegistry.php`, `EventEnvelope.php:58` | core knows the webhooks module; a shrink-only residue inventory already tracks it (`tests/Arch/core-companion-residue.json`) |
| 4 | Dead SPI hooks | `Spaces/ChatSpaceProvider.php:52,63,71` (`fillMessage`, `presentMessage`, `booted`); `Spaces/Space.php:294` `resource()` | public SPI that runtime never calls; `resource()` is a leftover of a removed admin-panel binding (F9) |
| 5 | Leftover extension tooling | `Documents/Internal/Console/MakeExtensionCommand.php`; doctor `CAP-EXT-010` mentions `extension_child_storage` | the extension registry is gone; the generator and check describe a mechanism that no longer exists (F15) |
| 6 | Resource lookup by Composer package name | `Plugins/Internal/PluginGraphCompiler.php:484` reads `PluginManifest::$package` and `InstalledVersions::getInstallPath()` to find event schemas | moving a module between packages changes behavior; this blocks a migration-free physical split |
| 7 | Space model map is untyped | `chatom:make-space` writes plural keys; runtime reads singular keys; unknown keys are ignored silently | a generated space writes into default tables; doctor does not notice (F7) |

### 1.3. What is good and must survive

- Module-first core layout with `Internal\` for everything non-public. The rule that every core file lives in a
  declared module is covered by `ArchitectureGatesTest`.
- Three-layer marking: `#[Api]`, `#[Spi(IMPLEMENT|CALL)]`, `\Internal\`. Per-package `php-api.json` is checked
  by `ApiClassificationTest` and `ApiManifestTest`, including negative fixtures.
- Boundary gates: core never imports companions (layering rules L1/L2), companions never import core `Internal` (L3), core
  never writes companion tables (L4), ownership of namespaces/commands/config keys/publish groups
  (`OwnershipGateTest`), and a shrink-only residue ratchet.
- One write path: operations pipeline with receipts (idempotency), outbox, audit and a repair flow with digest
  confirmation.
- Spaces: isolated table sets with their own id strategy. This is the right unit for schema ownership.

## 2. Criteria

### 2.1. Core, module or package

The boundary follows **responsibility**: which question the code answers, who uses it, why it changes and
where its dependencies point. Size and convenience are not criteria (same rule as AzGuard).

| Category | Lives in | Criteria | Mandatory properties |
|:--|:--|:--|:--|
| **Core** | `packages/core/src`, namespace `Chatom\<Module>` | any one: **K1** without it a write or decision is wrong or unsafe; **K2** shared language or SPI for ≥ 2 components; **K3** most chat apps need it from day one and it costs nothing unused | knows no module or package by name |
| **In-package module** | `packages/core/modules/<name>/src`, own root `Chatom\<Name>` | all of: **M1** only some apps need it and they enable it explicitly; **M2** it has its own artifacts (tables, config section, routes, commands, document nodes, a docs section); **M3** it has no meaning outside chatom | talks to core only through `#[Api]`/`#[Spi]`, events, pipeline stages and document nodes; imports no other module; disabled means zero tables, routes, queries and listeners |
| **Separate package** | `packages/<name>`, own Composer name | **P1** self-sufficient, with a purpose outside chatom internals: an integration with another product for that product's users (e.g. a Filament admin console). **P2** (chatom-specific, see 10): developer tooling whose *required* dependencies must never enter a production install | uses only `#[Api]`/`#[Spi]`; reaches a module only through core |

Guard against over-engineering:

- A candidate that only implements a core concept (another driver, another policy) and has no M2 artifacts stays
  in core next to its siblings.
- "Not everyone needs it" without M2 is not a reason for a module.
- "Needs its own package version" is not a reason for a package while versions are lockstep.

### 2.2. Decision per area

| Area | Category | Reason | What is wrong today |
|:--|:--|:--|:--|
| Actors, Authorization, Capabilities | core (K1) | who may do what; every write depends on it | S1: self role change and owner demotion |
| Channels, Members, Messages, Documents, ReadState | core (K1, K3) | the chat model | F12: typed-but-rejected `expectedRevision`; no member read API |
| Reactions, Pins, Mentions | core (K3) | per-space feature flags; tables exist in every space | F13: mentions only from nodes, type hard-coded to `user` |
| Spaces, Storage, Schema | core (K1, K2) | table ownership and isolation | F7: model-map key contract |
| Operations, Outbox, Events, Audit, Errors | core (K1, K2) | one write path, idempotency, delivery | webhook flag in `EventFamily` |
| Configuration, Diagnostics, Repair, Telemetry | core (K1) | safe install and recovery | `ProjectionCode` names forum/poll; doctor jargon and noise (F3, F4) |
| Plugins | core (K2) | the SPI every module uses | resource lookup by package name (1.2 #6) |
| Realtime ports and **broadcasting drivers** (Echo, Redis) | core (K3) | most chats are realtime; the drivers implement a core port; no M2 artifacts beyond a config section | separate package for 646 lines |
| **Presence/typing drivers** (cache, Redis) and endpoints | core (K3) | same as above; `PresenceStore`, `StartTyping` and the events are already core | separate package for 531 lines |
| **Search driver** (database) and endpoint | core (K3) | implements `Messages\Contracts\SearchDriver`; no artifacts | separate package for 389 lines |
| Agents (bot triggers) | core (K2) | SPI for bots; one pipeline stage; no tables or config of its own | — (watch: becomes a module if it grows artifacts) |
| Notifications, Retention | core (K2) | ports only, null driver | — |
| HTTP (REST controllers for core) | core (K3) | — | F1, F2 (REST member endpoints), F18 (`links` cursors) |
| Attachments | **module** + shared vocabulary in core (K2) | table, routes, config, upload pipeline (M2); forum and voice-message need the vocabulary | other modules import its classes |
| Webhooks | **module** | tables, delivery jobs, config (M2); opt-in (M1) | F11: no public way to register endpoints |
| Poll | **module** | tables, node, JS (M2) | table named `poll_extensions`; core `PRJ-POLL-TALLY` |
| Voice message | **module** | node, probe, JS (M2); `ffprobe` is optional at runtime | imports attachments |
| Forum | **module** | own space, 15 schema steps, routes, JS (M2); no use outside chatom (M3) | imports attachments; core enums carry its actions |
| Testkit | **package** (P2) | contract suites extend PHPUnit/Testbench; Pest, PHPUnit and Testbench are hard requires | — |
| `full` metapackage | **removed** | nothing to bundle once modules live in one package | — |
| Admin console (roadmap) | **package** (P1) | Filament integration for Filament users | not started |

Нужно обсудить: forum is 27% of the PHP code and a product in its own right. By the criteria it is still a
module (M3: it has no meaning without chatom), and size is not a criterion. It is the first candidate for a
post-1.0 physical split if it gains its own audience or release cadence.

### 2.3. The minimal core a newcomer sees

`composer require axiomasoft/chatom`, `chatom:install`, `php artisan migrate` gives:

- spaces, channels, members, messages, reactions, pins and mentions;
- REST and the PHP API;
- realtime through the configured driver (null by default);
- doctor and repair.

There are no module tables, routes or config sections until a module is enabled. The words a newcomer needs:
space, channel, member, message, actor, grant, document.

## 3. Layout

### 3.1. Packages and modules after consolidation

| Composer package | Contents | Who installs it |
|:--|:--|:--|
| `axiomasoft/chatom` | core + modules `attachments`, `webhooks`, `poll`, `voice-message`, `forum` | everyone |
| `axiomasoft/chatom-testkit` | contract suites, fixtures, fakes for plugin authors | `require-dev` |
| `axiomasoft/chatom-filament` (future) | admin console | Filament users |

npm mirrors this: `@axiomasoft/chatom` with subpath exports `/attachments`, `/poll`, `/voice-message`,
`/forum` (tree-shaken, peer dependencies unchanged), plus `@axiomasoft/chatom-testkit`.
Нужно обсудить: whether to merge the npm packages as well. Recommended for symmetry, but it can follow later
because npm names carry less lock-in.

C1 needs its own ADR (next free number after ADR-0005) that supersedes the package graph in
`docs/architecture/structure.md` and `layering-rules.md`. ADR-0001 is about the layout inside `src/` and is not
affected.

### 3.2. Tree and PSR-4

```text
packages/core/
├── composer.json            "autoload": {"psr-4": {
│                               "Chatom\\": "src/",
│                               "Chatom\\Attachments\\": "modules/attachments/src/",
│                               "Chatom\\Webhooks\\": "modules/webhooks/src/",
│                               "Chatom\\Poll\\": "modules/poll/src/",
│                               "Chatom\\VoiceMessage\\": "modules/voice-message/src/",
│                               "Chatom\\Forum\\": "modules/forum/src/" }}
├── src/                     core modules (Actors … Telemetry), incl. Realtime and Messages drivers
├── resources/contracts/     core php-api.json, openapi.json, json-schema, events, nodes.json
└── modules/<name>/
    ├── src/                 Chatom\<Name>\{Contracts,Data,Enums,Events,Exceptions,Models,Internal}
    ├── resources/contracts/ module php-api.json, events, nodes
    ├── database/  routes/  config/  js/  docs/  tests/
```

PSR-4 picks the longest prefix, so `Chatom\Forum\…` resolves only from `modules/forum/src`. An arch test
asserts that no core directory declares a module root, and that no module declares a namespace outside its root.

### 3.3. Registration and cost when off

- Modules are enabled by an allow-list: `chatom.modules => ['attachments', …]`, empty by default.
  `chatom:install` asks which modules to enable. This replaces discovery-by-installation plus the
  `chatom.plugins.disabled` deny-list for first-party modules. Third-party plugins keep package discovery.
- The core provider registers a disabled module's provider not at all. That means:
  - no routes, commands, config merge, listeners or pipeline stages;
  - no schema component, so `chatom:schema:sync` writes no tables.
- The plugin graph still checks `requires`, so `voice-message` without `attachments` fails at boot with a
  clear error.

### 3.4. Move map

| From | To | Note |
|:--|:--|:--|
| `packages/broadcasting/src/Internal/**` | `packages/core/src/Realtime/Internal/{Drivers,Pipeline,Services}` | its config section (`chatom-broadcasting` today) becomes a `chatom.broadcasting` key; one rename before 1.0 |
| `packages/presence/src/Internal/**` | `packages/core/src/Realtime/Internal/{Drivers,Http}` | routes behind a new config flag (name to be chosen) |
| `packages/search/src/Internal/**` | `packages/core/src/Messages/Internal/{Drivers,Services,Http}` | route behind a new config flag |
| `packages/{attachments,webhooks,poll,voice-message,forum}/**` | `packages/core/modules/<name>/**` | namespaces unchanged |
| `Attachments\Contracts\AttachmentProbe`, `Attachments\Enums\AttachmentType`, the attachment document-node data | `packages/core/src/Attachments/{Contracts,Enums,Data}` | core owns the shared vocabulary (K2); the module keeps upload, storage, table |
| forum actions in `ChannelAction`, forum/poll `ProjectionCode` cases | module-owned registrations through the plugin graph | see 4 and S-API-3 |
| `packages/full` | deleted | — |
| `PluginManifest::$package` resource lookup | provider-declared resource path | removes the packaging dependency |

Ревьюеру: once the vocabulary moves, `Chatom\Attachments` has a core part and a module part. PSR-4 longest
prefix does not allow that. Either name the core part `Chatom\Documents\Attachments` (recommended: it is
document vocabulary), or keep the module root as `Chatom\Attachments` and move only types that are not
attachments-specific. Decide this before the API freeze.

### 3.5. Physical split later

A module that later meets P1 moves from `modules/<name>` to `packages/<name>` with:

- the same namespace;
- the same plugin id, schema component name and table names, all of which derive from the space and the
  component, never from the Composer name;
- the same config key and routes.

`axiomasoft/chatom` then requires nothing new. The new package requires `axiomasoft/chatom`, and apps add one
`composer require`. No migration, no API change. Item 1.2 #6 is the only code obstacle to this today.

## 4. Module interaction

Rules:

1. **Module → core** only through `#[Api]`, `#[Spi]`, events, pipeline stages, document nodes and the plugin
   graph.
2. **Module → module:** never. Not even through the other module's `#[Api]`. Shared vocabulary moves into
   core. A dependency is declared by plugin id (`requires: ['chatom.attachments']`, a string, not a class
   import).
3. **Package → module:** only through core contracts. The admin console reads forum data through core
   operations and module events, not module models.
4. **Core → module:** never by name. Actions, projection codes, event-family flags and doctor checks are
   registered by the module through the plugin graph.

| From \ To | core | attachments | webhooks | poll | voice-message | forum |
|:--|:--|:--|:--|:--|:--|:--|
| attachments | api/spi | — | ✗ | ✗ | ✗ | ✗ |
| webhooks | api/spi, event families | ✗ | — | ✗ | ✗ | ✗ |
| poll | api/spi, nodes, pipeline | ✗ | ✗ | — | ✗ | ✗ |
| voice-message | api/spi, core attachment vocabulary | **today: imports** → ✗ | ✗ | ✗ | — | ✗ |
| forum | api/spi, spaces, core attachment vocabulary | **today: imports, subclasses model** → ✗ | ✗ | ✗ | ✗ | — |
| core | — | **today: none** | **today: webhook flag** → ✗ | **today: `PRJ-POLL-TALLY`** → ✗ | none | **today: actions, projection codes** → ✗ |

```mermaid
flowchart TB
  subgraph pkg["axiomasoft/chatom"]
    CORE["core: Api / Spi / events / pipeline / nodes / plugin graph"]
    A["modules/attachments"] --> CORE
    W["modules/webhooks"] --> CORE
    P["modules/poll"] --> CORE
    V["modules/voice-message"] --> CORE
    F["modules/forum"] --> CORE
  end
  TK["chatom-testkit (dev)"] --> CORE
  FIL["chatom-filament (future)"] --> CORE
```

`ForumAttachment` must not subclass the attachments model. The forum space maps the attachments entity to its
own table through the space model map, the core contract that already isolates channels and messages per space.

## 5. Stabilize before 1.0

Effort is in working days for one developer who knows the code. "Breaks" means a public break relative to rc.1.

### P0: blocks 1.0

| # | Item | Days | Risk | Breaks |
|:--|:--|--:|:--|:--|
| S1 | Role changes: forbid self-promotion; require `ManageMembers` (or owner) for changes by others; never let a non-owner demote an owner; compare actor type and id | 1 | low | behavior (security fix) |
| F7 | Space model map: one key set (singular), validated at boot; unknown key fails fast; generator writes the same keys; doctor checks that a space's models resolve to that space's tables | 1–1.5 | medium | generated spaces from rc.1 |
| F12 | `EditMessage::$expectedRevision` and `ChangeMemberRole::$expectedRevision` become required `int`, or `null` gets a defined meaning; `ChangeMemberRole` argument order matches `AddMember`; a member read API exposes the revision | 1 | low | constructor signatures |
| F15 | Remove forum/poll cases from `ChannelAction` and `ProjectionCode`; modules register actions and projection codes; remove `chatom:make-extension` and `CAP-EXT-010` | 1.5–2 | medium | enum cases |
| F9 | Remove or wire `fillMessage`, `presentMessage`, `booted`, `Space::resource()` | 0.5 | low | SPI surface |
| F2 | REST member add/remove: actor resolution through the configured actor providers | 0.5 | low | — |
| F18 | REST cursor lists: `links.next`/`links.prev` carry Laravel's raw cursor, which the API rejects (`422 #/cursor`); sign them like `meta.next_cursor` or drop `links` | 0.25–0.5 | low | wire (fix) |
| Schema | Section 6.3 items S1–S6 | 2 | medium | schema (fresh install) |

### P1: should land before 1.0

| # | Item | Days | Risk | Breaks |
|:--|:--|--:|:--|:--|
| C1 | Consolidation 3.1–3.4: modules into `axiomasoft/chatom`, drivers into core, `full` removed, allow-list | 3–4 | medium | Composer names, config |
| C2 | Shared attachment vocabulary into core; forum/voice-message stop importing attachments | 1 | low | namespaces of 3–4 types |
| C3 | Event families: webhook exposure registered by the webhooks module (residue inventory goes to zero) | 0.5–1 | low | — |
| C4 | Resource lookup by provider path instead of Composer package | 0.5 | low | `PluginManifest` SPI |
| F11 | Webhooks: a public API (or command) to register, rotate and disable endpoints | 1 | low | additive |
| F13 | Mentions: decide whether plain `@id` text is parsed; remove the dead regex otherwise; mention actor type from the actor provider | 0.5–1 | low | behavior |

### P2: may follow 1.0 (additive)

| # | Item | Days |
|:--|:--|--:|
| F3/F4/F5 | Doctor: collapse `definition-unverified` noise, drop internal jargon; `install` and `schema:sync` print human output (JSON behind `--json`) | 1 |
| F14 | Archived channels: define whether sends are rejected (Нужно обсудить) | 0.5 |
| F16 | `chatom:repair` without `--id`: error instead of a silent zero | 0.25 |
| F1 | REST channel create response matches the show response (`member_count`, `last_message_at`) | 0.25 |
| F17 | Config doc strings: `table_names` says "keyed by entity" but takes logical table names (`channels`), while `models` takes singular entities; generated `config-schema.md` repeats it | 0.25 |

### 5.1. Release gate for 1.0

- [ ] P0 done; S1 has a regression test per channel type.
- [ ] Layout 3.1 in code; `full` gone; module allow-list documented.
- [ ] Arch rules A1–A12 (9.3) green with empty ratchets for core → module.
- [ ] Schema 6.3 applied; `V1` steps are the only steps; a fresh install on PostgreSQL, MySQL and SQLite
      matches the schema snapshot.
- [ ] `php-api.json`, `openapi.json`, event schemas, `nodes.json` and `config-schema.json` regenerated and
      frozen as the 1.0 baseline; the BC checker compares later minors against it.
- [ ] `composer docs:check`, the glossary test and the VitePress build pass; the upgrade guide covers 0.5 → 1.0
      and rc.1 → 1.0.

### 5.2. API readiness by surface

| Surface | State | Verdict |
|:--|:--|:--|
| PHP API (`#[Api]`, 154 types) | classified, manifested, gated | ready after F12, F15, F9 |
| PHP SPI (`#[Spi]`, 187 types) | classified; contract suites in testkit | ready after F9, C4 |
| REST (`openapi.json`) | verified in simulations; member endpoints and `links` cursors fail | ready after F2, F18 (F1 optional) |
| Events and wire schemas | names and channels verified | ready after C3 |
| Document nodes | versioned with upgrade chains | ready |
| Config | schema-validated | changes with C1 (modules allow-list) |
| Database schema | see 6 | not frozen yet |
| Package names | 11 | changes with C1 |

## 6. Database schema freeze

### 6.1. What exists

- **Core component (per space):**
  - `space_state`, `channels`, `members`, `messages`, `reactions`, `pins`, `mentions`, `receipts`, `outbox`;
  - `audit_records` (component `audit`);
  - schema steps `V1` plus one `V2` step, `drop_reply_count`.
- **Modules:**
  - attachments: `attachments`;
  - webhooks: `webhook_endpoints` and `webhook_deliveries`, plus the alter step `replace_private_network_flag`;
  - poll: `poll_extensions` and `poll_votes`;
  - forum: 15 `V1` steps in its own space.
- Table names are `{space}_{entity}`. Migration and step ids are named by space and component, not by Composer
  package. That is why the physical split in 3.5 needs no migration.

### 6.2. Alignment with module boundaries

Every table has exactly one owning component, enforced by the ownership gate and layering rule L4. Core writes no module
table. The open alignment issue is per-space attachments: forum reaches the attachments table by subclassing
the module model (4). Under the target rule the space model map owns that mapping.

### 6.3. Changes before the freeze

| # | Change | Why |
|:--|:--|:--|
| S1 | Fold `V2/DropReplyCount` into `V1/CreateMessages` (no `reply_count`) | create-then-drop before 1.0 is churn every install would carry forever |
| S2 | Fold the webhooks `replace_private_network_flag` step into `V1` | same |
| S3 | Drop `members.unread_count` and `members.notifications` | never read or written by runtime code (only by tests); unread state comes from read markers |
| S4 | Rename `user_type`/`user_id` to `actor_type`/`actor_id` in `members`, `reactions`, `mentions` (and their indexes) | the API speaks of actors; `receipts` already uses `actor_*`; renaming after 1.0 is a breaking migration |
| S5 | Rename `poll_extensions` to `polls` | the extension registry no longer exists; the name describes a removed mechanism |
| S6 | Space model-map keys fixed and validated (F7); the space's `attachment` entity declared by the space, not by a forum subclass | the map is a schema contract: it decides which table receives writes |
| S7 | Space-scoped migration file dates: generated after the app's own migrations, or documented order | today space migrations are dated before app migrations, which surprises apps with foreign keys to users |

Нужно обсудить: S1/S2 assume rc.1 has no production databases to preserve. If it does, keep the steps and fold
them only in the schema snapshot that fresh installs use.

### 6.4. Extensibility rules (so later extraction needs nothing)

- Every table is owned by one component and named `{space}_{entity}`; no table carries the Composer package name.
- Modules never add columns to core tables. A module that needs per-message data owns a side table keyed by
  `message_id`, as poll and forum do.
- Apps extend data through `extra` JSON on channels and messages, not through new core columns.
- Ids follow the space's id strategy. No module assumes uuid or ulid.

### 6.5. Evolution after 1.0

- Minor versions: additive only. New tables, nullable columns, new indexes, each as a new step with a dry-run
  digest.
- Renames and drops only in a major, with a documented two-step path: add in N, stop reading in N, drop in N+1.
- The schema snapshot per database engine is part of the release gate; a diff without a step fails CI.

## 7. Order of work

1. **Schema and security** (P0 S1, F7, 6.3): about 4–4.5 days. First, because they change data and permissions.
2. **API stabilization** (P0 F12, F15, F9, F2, F18; P1 C2–C4, F11, F13): about 8–10 days. These move classes and change
   signatures, not data.
3. **Consolidation** (P1 C1): 3–4 days. Composer names, the allow-list, CI matrix, ownership gate, docs sync,
   the upgrade guide (rc.1 → 1.0 package table).
4. **1.0**: the release gate 5.1, frozen baselines.
5. **Physical split, only on demand**: a module that later meets P1 moves per 3.5. The Filament admin console
   starts as a separate package from day one.

Total before 1.0: about 15–18 days, before the docs and release work.

## 8. Layers inside core

```mermaid
flowchart TB
  HTTP["Http / Console (adapters)"] --> APP["Operations pipeline, Realtime, Repair, Diagnostics"]
  APP --> DOM["Channels, Members, Messages, Documents, Reactions, Pins, Mentions, ReadState, Spaces"]
  APP --> POL["Actors, Authorization, Capabilities"]
  DOM --> INFRA["Storage, Schema, Outbox, Events, Audit, Telemetry, Configuration"]
  POL --> DOM
  PLG["Plugins (graph, registrar)"] --> APP
```

| Layer | May depend on | Must not |
|:--|:--|:--|
| Adapters (HTTP, console) | application, domain contracts | domain `Internal` of another module |
| Application (operations, realtime, repair) | domain, policy, infrastructure contracts | HTTP |
| Domain (chat model) | infrastructure contracts | application, adapters |
| Policy (actors, authorization) | domain contracts | persistence internals |
| Infrastructure | — | domain behavior |

The package-level rules L1–L7 in `docs/architecture/layering-rules.md` stay valid. After consolidation, read
"feature package" there as "module", and that page and `core-boundary.md` get rewritten together with C1.
Forum's `ForumAttachment` subclassing the attachments model already breaks that page's rule against inheriting
from a class that is not a declared extension point.

Ревьюеру: these layer rules are not yet arch-tested (A9 in 9.3). The core-module rule (every file in a declared
module) is.

## 9. Philosophy

### 9.1. Principles

1. One write path: every mutation is an operation with a receipt, an audit record and outbox events.
2. Fail closed: unknown config keys, model-map keys, actor types and plugin ids are errors, not no-ops.
3. Core knows no module by name; modules know no module at all.
4. Data belongs to exactly one component; extraction moves classes, never data.
5. Public means marked: what is not `#[Api]` or `#[Spi]` is `Internal`, with no BC promise.
6. Strict types everywhere; value objects instead of arrays at boundaries; nullable only with a defined meaning.
7. No feature tiers: every module is part of the same open product and is enabled by config.

### 9.2. API markers

- `#[Api]`: called by apps. BC within a major.
- `#[Spi(IMPLEMENT)]`: implemented by apps and plugins. Adding an abstract method is a break.
- `#[Spi(CALL)]`: called by plugins.
- `\Internal\`: no promise.

Models are `spi implement` because apps subclass them per space. Every package and module keeps its own
`php-api.json`. The BC checker diffs it against the 1.0 baseline.

### 9.3. Automated rules

| # | Rule | Status |
|:--|:--|:--|
| A1 | Strict types, no debug leftovers | exists (`ArchTest`) |
| A2 | Every public type classified; no layer leak | exists (`ApiClassificationTest`) |
| A3 | Manifest equals code | exists (`ApiManifestTest`) |
| A4 | Core never imports a module/package namespace | exists (L1/L2), extend to `modules/*` |
| A5 | Modules never import core `Internal` | exists (L3), extend to `modules/*` |
| A6 | Core never writes module tables | exists (L4) |
| A7 | Ownership of namespaces, commands, config keys, tables | exists (`OwnershipGateTest`) |
| A7a | Core boots and passes its suite with zero companions (layering rule L6) | exists as the `*-core` CI cells; becomes "zero modules enabled" after C1 |
| A8 | No module imports another module | **new**; replaces the "only forum and voice-message may require attachments" allowance |
| A9 | Core layer rules (8) | **new**, ratchet on today's violations |
| A10 | No core enum case, config key or doctor check names a module | **new**; extends the residue ratchet to forum/poll |
| A11 | Each module root lives only in `modules/<name>/src` | **new** |
| A12 | Space model map keys validated at boot; generator output passes doctor | **new** (F7) |
| A13 | Schema snapshot per engine equals the steps | **new**, release gate |
| A14 | No plan or ticket ids in test names, inventories or docs | **new**; arch tests and the residue inventory still carry plan ids |

Existing violations go into a shrink-only ratchet, as the residue inventory already does.

### 9.4. Decision tree

```mermaid
flowchart TD
  Q1{"Without it, is a write or decision wrong or unsafe?"} -- yes --> CORE["core"]
  Q1 -- no --> Q2{"Shared language or SPI for 2+ components?"}
  Q2 -- yes --> CORE
  Q2 -- no --> Q3{"Needed by most apps and free when unused?"}
  Q3 -- yes --> CORE
  Q3 -- no --> Q4{"Own tables, config, routes, nodes or docs?"}
  Q4 -- no --> CORE2["core, next to its siblings"]
  Q4 -- yes --> Q5{"Purpose outside chatom (integration with another product)?"}
  Q5 -- no --> MOD["module: modules/<name>, own root, own plugin and provider"]
  Q5 -- yes --> PKG["separate package"]
```

### 9.5. Process

- Every change to a public surface: a short ADR in `docs/architecture/adr/` with the decision and the BC impact.
- Deprecation: `@deprecated` with the replacement in a minor, removal in the next major, listed in the upgrade
  guide.
- API budget: a new `#[Api]` type needs a use case from the docs simulations; prefer extending an existing
  operation.
- PR checklist: manifest regenerated, docs claim gate green, schema snapshot unchanged or with a new step.

## 10. Consistency with AzGuard

| Topic | AzGuard | Chatom | Note |
|:--|:--|:--|:--|
| Criteria K1–K3, M1–M3, P1 | defined | same | — |
| Module location and namespace | `packages/core/modules/<name>/src`, root `AzGuard\<Module>` | `packages/core/modules/<name>/src`, root `Chatom\<Module>` | same |
| Separate packages | Filament integration only | testkit and future Filament console | **deviation:** testkit is justified by P2 (dev-only hard dependencies). AzGuard's test kit has no test-framework requires and stays in core |
| Module ↔ module | never; shared need goes to core | same; attachment vocabulary goes to core | — |
| Package ↔ module | via core or a bridge owned by the dependent package | via core only | stricter: there is no bridge case today |
| Starting point | modules extracted *out of* core | packages folded *into* one package | opposite direction, same target shape |
| Markers | `@api`/`@spi`/`@internal` docblocks to add | `#[Api]`/`#[Spi]` attributes and manifests exist | chatom is ahead; AzGuard could adopt attributes |
| Arch rules | A1–A14 with ratchet | A1–A14 with ratchet | numbering is local to each doc |
| Schema freeze | additive-only minors, changes before freeze | same | — |
| Order | stabilize → 1.0 → physical split | same | — |
| Feature tiers | none | none | — |

## 11. Нужно обсудить

1. Consolidation before 1.0 (C1). It is cheap now because rc.1 is not published (Packagist and npm both return 404 on 2026-10-09). The alternative, keeping 10
   packages, fixes them under semver for the whole 1.x line.
2. Forum as a module, and the trigger for a later split (2.2).
3. npm consolidation into subpath exports (3.1).
4. Where the shared attachment vocabulary lives: `Chatom\Documents\Attachments` vs `Chatom\Attachments` (3.4).
5. Folding the pre-1.0 schema steps (6.3 S1/S2) if any rc.1 database must be preserved.
6. Archived channels and sends (F14).
7. Mention parsing from plain text (F13).
