---
title: Deprecation policy
description: How chatom announces a deprecation, how long it lasts, and what must exist before anything public is removed.
outline: [2, 3]
---

# Deprecation policy

chatom follows the [SemVer policy](/reference/semver-policy). This page covers the one rule that policy leaves to a process: how something public is retired.

## The rule

In the 1.x line a public element is deprecated in a **MINOR** release and removed no earlier than the next **MAJOR**. At least one MINOR release separates the announcement from the removal. There are no compatibility aliases in 1.0: every rename that happened before `1.0.0-rc.1` was a clean break, and aliases are not added retroactively.

## What announces a deprecation

A deprecation counts as announced only when every item that applies to the surface exists. A missing item makes the removal an unannounced breaking change.

| Surface | Required |
| --- | --- |
| Any | An entry under `Deprecated` in the `CHANGELOG.md` of the package, naming the successor or "no successor" |
| Any | A section in `UPGRADING.md` with the announced version, the removal version and the successor |
| PHP class, method, enum case | `@deprecated <version> <successor>` in the docblock of the element |
| Config key | `@deprecated` in the shipped config file; the reader still understands the old key and prefers the new one during the window |
| REST endpoint | `Deprecation` and `Sunset` response headers and a `Link` header with `rel="deprecation"` |
| Event type | The successor is published alongside the old type; the old representation stays through 1.x. See [wire versioning](/reference/wire-versioning) |
| TypeScript export | `@deprecated` in the TSDoc of the export |

## What does not count

- Silently dropping support.
- Removing something in a MINOR.
- A changelog line with no `@deprecated` marker and no `UPGRADING.md` entry.
- A mention in a README.

## Removal checklist

1. The element was announced in an earlier MINOR and the next release is a MAJOR.
2. `UPGRADING.md` states what was removed, what replaces it and what the consumer must do by hand.
3. The package `CHANGELOG.md` lists the removal under `Removed`, prefixed `**BREAKING**`.
4. The generated references (`composer docs:sync`, `composer generate:api-reference`) are regenerated.

Security reports follow [SECURITY.md](https://github.com/axiomasoft/chatom/blob/main/SECURITY.md).
