---
title: Extension points reference
description: Manifest-backed implementer and caller SPI boundaries and registration guidance.
outline: [2, 3]
---

# Extension points reference

The [generated PHP public API](/reference/public-api) lists available extension contracts in each package under **Extension SPI (implement)** and **Extension SPI (call)**. Use that inventory for exact FQCNs, signatures and since versions. The [SemVer policy](/reference/semver-policy) defines compatibility for each layer.

## Implementer contracts

Types marked `#[Spi(kind: IMPLEMENT)]` are contracts for implementations supplied by an application or plugin. Register them through the owning package's documented config or container binding. The core may check a separate optional capability with `instanceof`; adding a method to an existing implementer contract is breaking.

Actor providers, space definitions, channel types and document nodes expose such contracts. Package-owned integrations provide additional SPI when installed. Configuration and registration mechanisms are documented in [Spaces](/concepts/spaces), [Drivers](/reference/drivers), [Config schema](/reference/config-schema) and [Extending](/advanced/extending). Check the generated inventory before adopting a type from an example.

## Caller services

Types marked `#[Spi(kind: CALL)]` are services extension packages may call. Depend on their public contracts and declared extension points. A change in these signatures follows caller compatibility rules and receives its own changelog section.

Application-facing module interfaces belong to Application API and serve application calls.

## Operation stages

Use `StageDefinition` to contribute a `Stage` to a named operation and phase. Anchor to a core stage; the compiler preserves mandatory core order and rejects incompatible effects or phase moves. `OperationContext` carries write-once facts, including `SentMessage` for message projections. Database contributions belong in Project or Record; external I/O belongs in AfterCommit. See [Operation pipelines](/advanced/pipelines) for failure semantics and the generated graph.

## Package boundaries

Dependencies point toward the core. A feature package uses core public API/SPI and owns its own tables, migrations and implementation types. It must not import another package's Internal types or write to its tables. Repositories, model classes and pipeline internals are not substitution points merely because PHP can load them.

The [strict classification gate](/reference/api-snapshot) checks signature leaks and foreign Internal references. Package and consumer tests verify registration and behavior.
