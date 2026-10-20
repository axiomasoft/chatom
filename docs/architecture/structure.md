---
title: Package structure
description: Target package topology, namespaces, colocated JavaScript and ownership for 1.0.
outline: [2, 3]
---

> Status: target architecture for 1.0 (ADR-0006…0009); the repository reaches it at the end of the extraction.

# Package structure

The monorepo delivers core, five optional feature packages and a development testkit. Packages determine installation and versions; modules organize code inside each package. [ADR-0006](/architecture/adr/0006-package-boundary-1-0) defines this boundary and supersedes the single-package decisions D1–D3 of the 2026-10-09 audit.

The root Composer identity is `axiomasoft/chatom-monorepo` and is not published. Root path repositories and development autoloading support the composition suite; installable packages live under `packages/`.

## Package composition

| Directory | Composer package | npm package | PHP namespace root | Plugin ID |
| --- | --- | --- | --- | --- |
| `packages/core` | `axiomasoft/chatom` | `@axiomasoft/chatom` | `Chatom\` | Internal: `chatom.broadcasting`, `chatom.presence`, `chatom.search` |
| `packages/attachments` | `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` | `Chatom\Attachments\` | `chatom.attachments` |
| `packages/poll` | `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` | `Chatom\Poll\` | `chatom.poll` |
| `packages/voice-message` | `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` | `Chatom\VoiceMessage\` | `chatom.voice-message` |
| `packages/webhooks` | `axiomasoft/chatom-webhooks` | — | `Chatom\Webhooks\` | `chatom.webhooks` |
| `packages/forum` | `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` | `Chatom\Forum\` | `chatom.forum` |
| `packages/testkit` | `axiomasoft/chatom-testkit` (dev) | `@axiomasoft/chatom-testkit` | `Chatom\Testkit\` | — |

Core contains the kernel, chat domain, extension protocols, built-in drivers, REST and Agents. Optional packages own upload, polls, voice-message handling, webhook delivery and the forum bounded context respectively. The [core boundary](/architecture/core-boundary) explains the assignment criterion and lists all retained core modules.

## Dependency graph

```text
attachments   ──► core
poll          ──► core
voice-message ──► core
webhooks      ──► core
forum         ──► core
testkit (dev) ──► core

future: forum ──► comments ──► core
```

Arrows mean Composer `require`. Core requires no feature package. `suggest` grants no import permission: voice-message accesses files through core's `MessageFileSource`, not attachments. Voice-message and forum tests can use attachments through `require-dev`. Future sibling dependencies are permitted when declared, public and acyclic; [ADR-0007](/architecture/adr/0007-package-dependency-graph) defines the complete rules.

All packages start at `1.0.0`, then use independent SemVer. Composer requirements between them use `^1.0`, never `self.version` or `@dev` in published manifests. Local path repositories supply development versions. [ADR-0009](/architecture/adr/0009-versioning-and-publishing) defines tags and split repositories.

## Directory layout

```text
chatom/                         # development monorepo; root package is not published
├── composer.json               # path repositories and composition/development dependencies
├── package.json
├── pnpm-workspace.yaml         # packages/*; JS package.json at the package root
├── split.json                  # package prefixes to read-only split repositories
├── packages/
│   ├── core/
│   │   ├── composer.json, package.json, CHANGELOG.md, README.md
│   │   ├── phpunit.xml, testbench.yaml, composer-dependency-analyser.php, .gitattributes
│   │   ├── src/                # Chatom\; existing core module layout retained
│   │   ├── config/chatom.php, database/, routes/api.php
│   │   ├── resources/contracts/, stubs/
│   │   ├── js/{core,vue,react,widget}/
│   │   └── tests/              # core-only, without feature-package imports
│   ├── attachments/
│   │   ├── composer.json, package.json, CHANGELOG.md, README.md
│   │   ├── phpunit.xml, testbench.yaml, composer-dependency-analyser.php, .gitattributes
│   │   ├── src/, config/, database/, routes/, resources/contracts/, docs/
│   │   ├── js/{headless,vue,react}/
│   │   └── tests/              # Unit/, Feature/, Contract/, Fixtures/, Pest.php, TestCase.php
│   ├── poll/                   # same package-owned layout where applicable
│   ├── voice-message/
│   ├── webhooks/               # no js/ or package.json
│   ├── forum/
│   └── testkit/                # existing layout retained
├── examples/{acme-badge,echo-bot,laravel-comments,typescript-chat,forum}/
├── apps/playground/
├── docs/                       # VitePress; docs/packages/<slug>/ mirrors package docs
├── scripts/, bench/, tools/
└── tests/                      # composition and repository-wide governance
    ├── Arch/, Integration/Composition/, Integration/Extraction/
    └── Golden/, Performance/, Consumers/, Fixtures/, Support/
```

The final tree has no `packages/core/modules/*`. Each package owns its applicable source, configuration, routes, schema, resources, documentation and tests. Package `docs/` is the source for `scripts/docs/sync-package-docs.php`, which publishes its mirror under `docs/packages/<slug>/`.

### Feature modules

Inside each package, module-first layout is retained: `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}` with implementation under `Internal\`. A feature package owns `Chatom\<Name>\`; forum may organize submodules beneath that root. Core modules keep their existing names and paths.

Public classification uses `#[Api]` and `#[Spi]`; namespace visibility alone does not grant a cross-package contract. Architecture gates check module placement, type uniqueness and internal imports. Extraction changes the delivery path, preserving FQCNs and stored identities.

### Tests

| Location | Namespace | Responsibility |
| --- | --- | --- |
| `packages/core/tests` | `Chatom\Tests\` | Core-only behavior, using core's own vendor without feature packages |
| `packages/<slug>/tests` | `Chatom\<Name>\Tests\` | One package's behavior with its required and development dependencies |
| Root `tests/` | `Chatom\Tests\` | Composition, architecture, ownership, golden, performance, consumers and extraction |

A test using core plus one feature belongs in that package when its harness supports it. Tests requiring multiple features or the root harness remain at root. New composition scenarios use `tests/Integration/Composition/`; architecture and ownership gates remain at root.

### JavaScript packages

JavaScript follows the PHP delivery unit. Each npm package has its own root `package.json`, `js/` source and `dist/` artifacts. Framework peers are optional; feature packages peer on `@axiomasoft/chatom ^1.0.0`.

| Former core subpath | Target package/subpath |
| --- | --- |
| `@axiomasoft/chatom/attachments`, `/attachments/vue`, `/attachments/react`, framework CSS | `@axiomasoft/chatom-attachments`, `/vue`, `/react`, `/vue/style.css`, `/react/style.css` |
| `@axiomasoft/chatom/poll/vue`, `/poll/react`, CSS | `@axiomasoft/chatom-poll/vue`, `/react`, CSS |
| `@axiomasoft/chatom/voice-message/vue`, `/voice-message/react`, CSS | `@axiomasoft/chatom-voice-message/vue`, `/react`, CSS |
| `@axiomasoft/chatom/forum`, `/forum/vue`, `/forum/vue/style.css` | `@axiomasoft/chatom-forum`, `/vue`, `/vue/style.css` |

Core retains `.`, `./vue`, `./vue/style.css`, `./vue/theme.css`, `./vue/theme/*.css`, `./react`, `./widget`, `./widget/chatom-widget.js` and `./package.json`. No re-export shims are provided because npm has not been published. Publication uses `pnpm publish`, which rewrites workspace references into real ranges.

## Ownership and provider rules

Each package's `extra.chatom.owns` declares namespaces, paths, tables, config roots, publish tags, commands, routes, event types, npm exports, plugin IDs and schema components. Ownership gates reject overlaps and unresolved declarations.

Composer-installed features register through Laravel auto-discovery and `Plugins::add()`. Capabilities determine availability in a space. Global disabling uses `extra.laravel.dont-discover` or the existing `chatom.plugins.disabled` key. `Plugins::module()` and `chatom.modules` are removed in the target model. Package removal does not remove data; the registry reports retained components as `unregistered`.

Configuration roots remain `chatom`, `chatom-attachments`, `chatom-webhooks`, `chatom-forum` and `chatom-voice-message`. Packages use typed `PluginRegistrar` methods rather than writing another package's configuration. Schema components own their tables; [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle) defines companion tables, registry tracking and explicit uninstall.

## See also

- [Core boundary](/architecture/core-boundary)
- [Layer dependency rules](/architecture/layering-rules)
- [Design philosophy](/architecture/philosophy)
