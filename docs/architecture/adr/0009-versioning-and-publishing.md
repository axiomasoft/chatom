---
title: "ADR-0009: Versioning and publishing"
description: Independent package versions, release tags, split repositories and pnpm publication.
outline: [2, 3]
---

# ADR-0009: Versioning and publishing

## Status

Accepted, 2026-10-19. Target publishing model for the 1.0 package distribution in [ADR-0006](/architecture/adr/0006-package-boundary-1-0); this record does not publish artifacts.

## Context

The monorepo is the source of truth for independently installable packages. A future forum release adopting comments must not force a core major release. Package versions and tags therefore need to identify the package whose compatibility changed.

Packagist does not support indexing package manifests from repository subdirectories; its [subdirectory-support issue](https://github.com/composer/packagist/issues/472) is closed. Read-only split repositories put each package manifest at a repository root. For JavaScript, [pnpm's workspace publishing documentation](https://pnpm.io/workspaces#publishing-workspace-packages) specifies replacement of `workspace:` dependencies when packing or publishing.

## Decision

### Versions and dependency ranges

All packages start together at **1.0.0**. Subsequent versions follow **independent SemVer**. A breaking change in forum increments forum's major version; it does not increment core's major version unless core's own surface changes.

Composer requirements between packages use **`^1.0`** at this starting boundary. Published manifests never use `self.version`, `@dev` or `dev-main` to express these dependencies. Local path repositories assign stable versions through `options.versions`. A package's `../*` path repository supports its isolated development harness; Composer ignores repositories declared by dependencies, so it is not a consumer installation source.

### Tags and split repositories

Monorepo tags use **`<slug>/vX.Y.Z`**, including `core/vX.Y.Z` for core. The split mapping uses `packages/<slug>` as its prefix and `axiomasoft/chatom-<slug>` as the read-only destination. Core's Composer identity remains `axiomasoft/chatom` even though its split repository is `axiomasoft/chatom-core`.

| Slug | Composer package | Monorepo initial tag | Split repository |
| --- | --- | --- | --- |
| `core` | `axiomasoft/chatom` | `core/v1.0.0` | `axiomasoft/chatom-core` |
| `attachments` | `axiomasoft/chatom-attachments` | `attachments/v1.0.0` | `axiomasoft/chatom-attachments` |
| `poll` | `axiomasoft/chatom-poll` | `poll/v1.0.0` | `axiomasoft/chatom-poll` |
| `voice-message` | `axiomasoft/chatom-voice-message` | `voice-message/v1.0.0` | `axiomasoft/chatom-voice-message` |
| `webhooks` | `axiomasoft/chatom-webhooks` | `webhooks/v1.0.0` | `axiomasoft/chatom-webhooks` |
| `forum` | `axiomasoft/chatom-forum` | `forum/v1.0.0` | `axiomasoft/chatom-forum` |
| `testkit` | `axiomasoft/chatom-testkit` | `testkit/v1.0.0` | `axiomasoft/chatom-testkit` |

`split.json` records the prefix-to-repository mapping; `split.yml` pushes the split commit and the plain tag **`vX.Y.Z`** into the destination repository. Tooling takes a slug so adding a package does not require package-specific branches.

### npm publication

JavaScript follows its PHP delivery unit and version: `@axiomasoft/chatom`, `@axiomasoft/chatom-{attachments,poll,voice-message,forum}` and `@axiomasoft/chatom-testkit`. Webhooks has no JavaScript package. Feature packages peer on `@axiomasoft/chatom ^1.0.0`; framework peers are optional.

Publish each npm package with **`pnpm publish`**. Local `workspace:^` references are converted to real ranges by pnpm packaging. `npm publish` is not the supported publishing path because it leaves the workspace protocol unresolved. Extracted module subpaths receive no re-export shims: these npm packages have not been published.

### Outside this extraction

Creating remote repositories, configuring secrets and registering packages on Packagist are owner/release operations outside this extraction. This decision specifies the target and tooling configuration; it does not authorize tags, pushes, workflow runs or publication during extraction.

## Consequences

Consumers can adopt feature releases independently through compatible dependency ranges. The monorepo retains integration testing and one source of truth; split repositories serve distribution only. Each package owns its changelog and compatibility assessment. Published artifacts must contain real dependency ranges rather than local development identities.

## Alternatives considered

- **Single package with modules:** rejected because optional features cannot release or install independently.
- **11 packages incl. drivers:** rejected under ADR-0006 because dependency-free drivers are not separate delivery units; independently versioning them would add bookkeeping without a useful boundary.
- **Lockstep versions and `self.version`:** rejected because unrelated packages would need synchronized releases and a feature major would constrain core unnecessarily.
- **Packagist directly from monorepo subdirectories or `npm publish`:** rejected because those paths do not provide the required PHP manifest discovery and pnpm workspace-range conversion respectively.
