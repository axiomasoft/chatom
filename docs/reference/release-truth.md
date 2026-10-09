---
title: Release truth
description: Which documentation claims are current packed-artifact guarantees, and which are illustrative, target or historical.
release_truth: current
---

# Release truth

Documentation is a projection of product truth. A **current** claim is true of a
named packed Composer or npm artifact. A path repository, an npm workspace link
and a generated HTML snapshot are not that proof.

[[toc]]

## Classes

| Class | Meaning |
| --- | --- |
| **current** | Exact packed artifact, fixture and observable assertion. The docs claim gate runs it. |
| **illustrative** | Intentionally partial example. Never executed as a guarantee. Unmarked fences are illustrative. |
| **experimental** | Present, not a release guarantee. |
| **target** | Intended architecture, not available in the current release. |
| **historical** | Superseded spelling or layout. Kept so upgrades can find it. |

The executable inventory is `tests/Consumers/Docs/claim-manifest.json`. Public
export inputs for generated API reference are
`tests/Consumers/Docs/api-reference-inputs.json` (the public inventory plus package
exports, not a source glob).

## Packed install names that are current

```sh chatom-claim=INST-ENGINE-REQUIRE
composer require axiomasoft/chatom
```

```sh chatom-claim=INST-FULL-REQUIRE
composer require axiomasoft/chatom-full
```

`axiomasoft/chatom-core` is not an install name. Forum, poll and voice-message keep
`axiomasoft/chatom-forum`, `axiomasoft/chatom-poll` and `axiomasoft/chatom-voice-message`.

## Operator commands that are current on the engine artifact

`chatom:doctor`, `chatom:repair` and `chatom:restore-rehearse` are engine
commands in the current packed core. The core smoke checks doctor and repair
registration, and the packed comments consumer uses the same `0.5.0` archive bytes.
Repair is dry-run until `--apply`. `chatom:relay` is supplied by the delivery
package.

Cookbooks: [Diagnosis](/operations/diagnosis), [Recovery](/operations/recovery),
[Retry](/guides/retry-and-reconnect), [Privacy](/guides/privacy),
The 1.0 release does not provide an upgrade from the retired monolith.

## What a failing current claim does

The gate turns RED and the behaviour returns to its owner (wire contracts,
packages, operations). Prose is not allowed to relabel a missing
behaviour as current.

See [Installation](/getting-started/installation) and [Package structure](/architecture/structure).
