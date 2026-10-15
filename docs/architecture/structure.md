---
title: Package structure
description: Current package topology, Composer dependencies, namespaces and colocated TypeScript clients.
outline: [2, 3]
---

# Package structure

The monorepo contains ten PHP source packages and one Composer metapackage. Its root `composer.json` supplies development dependencies and path repositories; installable packages live under `packages/`. The current development release is `1.0.0-rc.1`. Internal package requirements use `self.version`; the root path repository assigns that same version to every package.

## Package composition

| Directory | Composer package | PSR-4 root | Chatom requirements |
| --- | --- | --- | --- |
| `packages/core` | `axiomasoft/chatom` | `Chatom\` (the broadcasting, presence and search adapters live in `src/Broadcasting`, `src/Presence`, `src/Search`) | — |
| `packages/core/modules/attachments` | `axiomasoft/chatom` (module `chatom.attachments`) | `Chatom\Attachments\` | `axiomasoft/chatom` |
| `packages/core/modules/webhooks` | `axiomasoft/chatom` (module `chatom.webhooks`) | `Chatom\Webhooks\` | `axiomasoft/chatom` |
| `packages/core/modules/forum` | `axiomasoft/chatom` (module `chatom.forum`) | `Chatom\Forum\` | `axiomasoft/chatom` |
| `packages/core/modules/poll` | `axiomasoft/chatom` (module `chatom.poll`) | `Chatom\Poll\` | `axiomasoft/chatom` |
| `packages/core/modules/voice-message` | `axiomasoft/chatom` (module `chatom.voice-message`) | `Chatom\VoiceMessage\` | `axiomasoft/chatom` |
| `packages/testkit` | `axiomasoft/chatom-testkit` | `Chatom\Testkit\` | `axiomasoft/chatom` |
| `packages/full` | `axiomasoft/chatom-full` | `—` | `axiomasoft/chatom` |

`axiomasoft/chatom` is the engine. `axiomasoft/chatom-full` has type `metapackage`, no source or autoloader, and installs only the engine; attachments, webhooks, poll, forum and voice-message are its modules. Broadcasting, presence and search are part of the engine package; testkit is a separate install. The engine requires no companion package. Its other runtime requirements are PHP extensions, Laravel, Illuminate components, Carbon, Ramsey UUID and Symfony HttpFoundation, as declared in its manifest.

## Dependency graph

```text
chatom-full  → chatom

chatom (webhooks module)    → chatom
chatom (poll module)    → chatom
chatom (attachments module)    → chatom
chatom (forum module)   → chatom
chatom (voice-message module)   → chatom
chatom-testkit → chatom
```

The forum → attachments edge is part of the plugin dependency rule ([core boundary](/architecture/core-boundary#plugin-dependency-edges)): `chatom.forum` names no plugin and uses only the public `Attachment` model. Voice-message registers a media probe and names no plugin; the attachments module supplies the files. Presence uses the core broadcast-driver contract, so it has no hard dependency on broadcasting. The old delivery and push packages are absent; core retains the push contract and null driver.

## Directory layout

Each PHP package owns its `src/`, its applicable config, routes, migrations and resources, and its `tests/` suite. Package tests run through `scripts/test-packages.sh`; cross-package integration, architecture, consumer and golden tests stay under root `tests/`. `packages/testkit/src` supplies shared Testbench helpers and guards, and has no Laravel service provider. Other source packages declare their provider in `extra.laravel.providers`.

TypeScript code is colocated under `packages/<name>/js`, and module JavaScript under `packages/core/modules/<module>/js`. Two packages publish npm artifacts; the module subpaths are part of `@axiomasoft/chatom`:

| Directory | npm package | Entry points |
| --- | --- | --- |
| `packages/core/js` | `@axiomasoft/chatom` | `.`, `./vue`, `./react`, `./widget`, Vue CSS |
| `packages/core/modules/attachments/js` | `@axiomasoft/chatom` | `./attachments`, `./attachments/vue`, `./attachments/react`, framework CSS |
| `packages/core/modules/forum/js` | `@axiomasoft/chatom` | `./forum`, `./forum/vue`, `./forum/vue/style.css` |
| `packages/core/modules/poll/js` | `@axiomasoft/chatom` | `./poll/vue`, `./poll/react`, framework CSS |
| `packages/core/modules/voice-message/js` | `@axiomasoft/chatom` | `./voice-message/vue`, `./voice-message/react`, framework CSS |
| `packages/testkit/js` | `@axiomasoft/chatom-testkit` | `.` |

These packages build ESM and declarations into their package-local `dist/`. The root pnpm workspace also contains `apps/playground`, a private application. The VitePress documentation remains under `docs/`. Composer archives exclude JavaScript, package test harnesses and development metadata through each source package's `.gitattributes`; npm artifacts use their own `package.json` file lists.

### Feature modules

Every package is split into feature modules. The core's first namespace segment comes from a closed
list — `Actors`, `Agents`, `Audit`, `Authorization`, `Capabilities`, `Channels`, `Configuration`, `Diagnostics`,
`Documents`, `Errors`, `Events`, `Http`, `Members`, `Mentions`, `Messages`, `Notifications`, `Operations`, `Outbox`,
`Pins`, `Plugins`, `Reactions`, `ReadState`, `Realtime`, `Repair`, `Schema`, `Spaces`, `Storage`, `Support`,
`Telemetry` — plus the package root (`ChatomServiceProvider`, `Chatom`, `ChatManager`, `Facades\`) and a root
`Internal\` for package-wide commands. A companion owns `Chatom\<Package>\` and is one module (the forum has
sub-modules such as `Chatom\Forum\Topics\`). Segments owned by companions are never core modules.

Inside a module, public types sit in `Contracts/`, `Data/`, `Enums/`, `Events/` and `Exceptions/`; the implementation
sits in `Internal/` (`Models`, `Persistence`, `Services`, `Http`, `Console`, `Jobs`, `Policies`, `Pipeline`, …).
Types that other packages or applications reference (models, the base HTTP controller,
send-pipeline pipes, id strategies) are classified with `#[Api]` or `#[Spi]`. An architecture
test fails on a core file outside the declared modules, on a type declared twice, and on a companion importing
anything under `\Internal\`.

Test namespaces mirror the code namespace with `Tests` after the package root: `Chatom\Tests\Feature\…`, `Chatom\Forum\Tests\Unit\…`.

## Ownership and provider rules

`extra.chatom.owns` in each source package manifest declares owned namespaces, tables, configuration keys, publish tags, commands, routes, event types and npm names. `tests/Arch/OwnershipGateTest.php` checks these declarations against static and live surfaces with zero violations, overlaps or unresolved declarations. There is no ownership baseline or baseline-writing mode.

Providers use `Illuminate\Support\ServiceProvider`. `register()` installs container bindings and merges the package's own configuration; `boot()` loads its routes and migrations and registers console resources. Companions contribute to core registries through the plugin SPI (`Chatom\Plugins\Plugins::add()` and `PluginRegistrar`); direct writes to `chatom.*` configuration are forbidden outside core. Registrations store class names and scalars for `config:cache` compatibility.

Configuration files use package-owned roots: `chatom`, `chatom-attachments`, `chatom-webhooks`, `chatom-forum` and `chatom-voice-message`. Core owns the driver axes, the presence TTL configuration, `chatom.broadcasting.max_payload_bytes` and `chatom.route.endpoints`. Packages with migrations load them without requiring publication, and no package publishes migrations; `chatom:schema:sync` writes the files of non-default spaces into the application.

Plugin mechanisms and remaining vocabulary are recorded in [Core boundary](/architecture/core-boundary#residual-core-vocabulary). Dependency and public-surface rules are in [Layer dependency rules](/architecture/layering-rules).

## See also

- [Core boundary](/architecture/core-boundary)
- [Layer dependency rules](/architecture/layering-rules)
- [Installation](/getting-started/installation)
