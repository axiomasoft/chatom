---
title: PHP API manifest
description: Package-owned PHP API and SPI manifests, strict classification and deterministic generation.
outline: [2, 3]
---

# PHP API manifest

Each package records its classified PHP surface in `packages/<pkg>/resources/contracts/php-api.json`. The [PHP public API](/reference/public-api) is generated from those manifests; the [SemVer policy](/reference/semver-policy) defines compatibility by layer.

## What is captured

A `chatom.php-api/1` manifest contains the package key and a sorted `types` map. Every type records its FQCN, kind, layer (`api` or `spi`), `since` and, for SPI, `spiKind` (`implement` or `call`). Depending on type kind it also records modifiers, parent/interfaces, public properties, canonical method signatures and enum cases. Internal types and members are excluded.

Signatures include parameter names, declaration order, types and defaults. Package-owned manifests also include platform metadata for package identity, provider registration, config, routes, commands, publish tags and middleware. Platform metadata does not make the implementing PHP classes public.

## Generation and CI

```bash
php scripts/generate-api-manifest.php
php scripts/generate-api-manifest.php --check
php scripts/generate-api-reference.php --php-api
php scripts/generate-api-reference.php --check
composer test:api-manifest
composer test:api-classification
```

Generation is deterministic: package/type/method keys are sorted and parameter order is preserved. Manifest generation compares two independent builds; reference checks compare generated content to committed pages. `--check` performs comparison without updating files. CI checks the committed manifests and strict classification; `composer check` also checks generated reference pages. Derived files must be regenerated through their scripts rather than edited manually.

## Strict classification

`tests/Arch/ApiClassificationTest.php` requires zero violations from `ApiSurface`. Every production PHP type is explicitly API/SPI or belongs to an `Internal` namespace. The rules reject conflicting classification, unclassified types, invalid layer/type combinations (including non-final Application API classes), leaks of internal or unclassified types through signatures, and foreign-package Internal references. Negative fixtures prove each rule. There is no classification baseline or update bypass.

Application API uses `#[Api]`; Extension SPI uses `#[Spi(kind: IMPLEMENT)]` or `#[Spi(kind: CALL)]`. A facade or data object is covered by its declared classification. Examples must import only classified public types.

## Verification limits

A manifest detects shape drift, not its SemVer severity or all behavior changes. Authorization, transaction ordering, side effects, delivery guarantees and error responses still need behavior tests. Human-readable error messages carry no compatibility promise. Wire schemas, config and migration behavior have their own checks; a PHP manifest is not a packed-install or wire compatibility proof.

See [Public surface](/reference/public-surface), [Extension points](/reference/extension-points) and [SemVer policy](/reference/semver-policy) for usage boundaries.
