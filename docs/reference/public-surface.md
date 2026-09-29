---
title: Public API surface
description: Application API, Extension SPI and Internal boundaries of chatom.
outline: [2, 3]
---

# Public API surface

The [generated PHP public API](/reference/public-api) is the complete inventory of public types and signatures, grouped by Composer package and layer. It is generated from package-owned `php-api.json` manifests. Compatibility rules live in [SemVer policy](/reference/semver-policy).

## Application API

Types marked `#[Api]` are called by consumer applications. The `Chatom\Facades\Chatom` facade resolves module interfaces. Their methods take public commands, queries and identifiers and return immutable views or pages. Applications call these interfaces; they do not implement them. Consult the generated inventory for the facade accessors, module signatures and data shapes.

The core stays transport-agnostic. Feature-package types are available only when their owning Composer package is installed; each generated section names that package. Package identity and provider discovery are platform metadata.

## Extension SPI

`#[Spi(kind: IMPLEMENT)]` declares a consumer implementation contract. Adding even an optional parameter or a new method can break an existing implementation. Extension authors register implementations through the declared configuration/container mechanism.

`#[Spi(kind: CALL)]` declares public services extension packages may call. Its compatibility follows Application API caller rules. Dependencies point toward the core; plugins use core public contracts and declared extension points and do not write to another package's tables.

See the generated inventory for every SPI type and [Extension points](/reference/extension-points) for registration guidance.

## Internal

Types under `\Internal\` carry no compatibility promise. Concrete adapters, repositories, pipelines, Eloquent models and query builders are implementation details. Consumer examples use public API/SPI only; visibility alone does not establish a contract.

Every production type must be classified. The [PHP API manifest](/reference/api-snapshot) describes the strict classification and signature checks that enforce these boundaries.
