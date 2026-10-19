---
title: "ADR-0007: Package dependency graph"
description: Acyclic Composer dependencies, public package seams and schema dependency rules.
outline: [2, 3]
---

# ADR-0007: Package dependency graph

## Status

Accepted, 2026-10-19. Target architecture for 1.0, enforced as extraction proceeds. Complements [ADR-0006](/architecture/adr/0006-package-boundary-1-0).

## Context

Independently delivered features can build on other features. A blanket sibling-package prohibition prevents a future forum from using comments. Unrestricted imports would instead create hidden dependencies, cycles and coupling to unpublished implementation details. Composer requirements and declared public types must determine the graph.

## Decision

### Dependency rules

1. A runtime edge `A → B` exists if and only if `packages/A/composer.json` lists `axiomasoft/chatom-B` in `require`, or `axiomasoft/chatom` for core.
2. Package code may reference its own namespace, public `#[Api]`/`#[Spi]` types of required packages, Illuminate/Symfony/PSR and its own Composer dependencies. This covers `use`, FQCN strings, `::class` and `class_exists`. Another package's `\Internal\` namespace is always forbidden.
3. The graph is acyclic. Core requires no `axiomasoft/*` package.
4. `suggest` creates no edge and grants no import permission. Voice-message uses core's `MessageFileSource` SPI for files; it does not import attachments to implement that behavior. Checking another package's existence with `class_exists` to select behavior is forbidden.
5. A schema component may create foreign keys only to tables of components in its `dependsOn()`, in the same space. Those dependencies may name only core components or components from required packages.
6. Code does not mention another package's plugin ID; composition tests are the exception. A needed neighboring feature is expressed through a capability or a core SPI.
7. Package tests may also import public types from their own `require-dev`. Voice-message and forum use attachments this way to exercise file upload. Foreign `\Internal\` imports remain forbidden in tests.

### Graph

Arrows point from a dependent to a required package:

```text
attachments   ──► core (axiomasoft/chatom)
poll          ──► core
voice-message ──► core
webhooks      ──► core
forum         ──► core
testkit (dev) ──► core

voice-message -- suggest only --> attachments   (no runtime edge)
forum         -- suggest only --> attachments   (no runtime edge)
voice-message tests ── require-dev ──► attachments
forum tests         ── require-dev ──► attachments

future: comments ──► core
        forum    ──► core + comments
```

The future forum → comments edge is legitimate once forum declares comments in `require`. It uses comments' public contracts and keeps the graph acyclic. Existing forum schema steps are not rewritten: adoption can introduce a later integration component depending on `core`, `comments` and `forum`, with comments performing its own backfill. See [ADR-0008](/architecture/adr/0008-data-extension-and-component-lifecycle).

### Enforcement

`tests/Arch/PackageGraphTest.php` checks the dependency graph and references: it scans `src/` against `require`, and `tests/` against `require` plus `require-dev`. It rejects cycles, core requirements on feature packages, foreign internal types, undeclared imports, schema dependencies outside required packages and forbidden plugin-ID coupling. Ownership and package-boundary gates complement this check; a `suggest` entry never suppresses a violation.

## Consequences

Layered feature packages are allowed without an exhaustive allowlist of sibling edges. Every runtime edge is installable through Composer, and development composition does not silently become a production dependency. Events report facts; commands and queries cross boundaries through operations and contracts, not event-based RPC or another package's configuration root.

The model-backed core operation facts retained by [ADR-0005](/architecture/adr/0005-operation-facts-at-package-seams) remain valid: pipeline stages may read `Message` attributes in the same transaction. They may not call `save()`/`update()` or lazy-load relations from another package. Outside the pipeline, reads use ports returning views, such as `Messages::find()` and `MessageView`.

## Alternatives considered

- **Single package with modules:** rejected because it hides installation dependencies and cannot express independently versioned forum → comments composition.
- **11 packages incl. drivers:** rejected because the dependency-free drivers belong in core under ADR-0006; more vertices do not provide useful boundaries.
- **No sibling-package dependencies:** rejected because an acyclic graph of declared public dependencies supports the required future composition without moving feature contracts into core.
