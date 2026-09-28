---
title: Layer dependency rules
description: The direction dependencies are allowed to point in chatom — core, feature packages, consumer, host application — the mechanisms allowed to cross a layer boundary, and the forms of coupling that are forbidden.
outline: [2, 3]
---

# Layer dependency rules

chatom's architecture is layered, and the layering is meant to be a checkable rule, not just a diagram. This page names what each layer is allowed to know about the layers around it, which mechanisms are legitimate ways to reach across a package boundary, and which forms of coupling are forbidden outright.

**Current graph (D20, D32).** "Core" in the rules below is the engine package `axiomasoft/chatom`. Companions require that engine and do not require each other, except `axiomasoft/chatom-forum` and `axiomasoft/chatom-voice-message`, which require `axiomasoft/chatom-attachments`. The engine does not require a companion. Search is a `suggest` entry, not part of `axiomasoft/chatom-full`.

## Layers and what each is allowed to know

| Layer | Allowed to know | Not allowed to know |
| --- | --- | --- |
| **Core** | Laravel (`illuminate/*`) and its own public module types (outside `\Internal\`) | Nothing about feature-package namespaces; nothing about a specific host application |
| **Feature package** (forum, poll, voice-message, webhooks, broadcasting, attachments, presence, search) | The core's public surface — contracts, facade, declared extension points | Internal (unpublished) core classes; the internals of another feature package |
| **Consumer** | The public surface of *every installed package* — contracts, facades, config, resources | The internal implementation of any package, beyond what that package declares public |
| **Host application** | Is the source of `auth`/entities (a `Actor`, a `ActorProvider`) that packages consume through a contract | — the host is not a chatom package; the direction is reversed: packages read the host through a declared contract, never the other way around |

Knowledge flows strictly downward through this list. The host application sits outside the pyramid as a *supplier* of contract implementations, not as a layer of it.

The forum → attachments edge makes the existing space model dependency explicit; P08.4 owns the final SPI decision. All internal Composer edges use `self.version`. Core outbox owns intent and generic fanout; webhooks and broadcasting own delivery mechanisms. Temporary contributions use `LegacyRegistration` and the [removal-owner inventory](./core-boundary#временные-швы), never a direct companion write to core configuration.

## The invariants

These are the checkable rules the layering above reduces to. Treat them as the minimum required set — extending them is fine, weakening any of them is not.

| # | Invariant | How it's checked |
| --- | --- | --- |
| L1 | The core contains not a single `use` from a feature-package namespace | `tests/Arch/ArchitectureGatesTest.php` (scanner + core-companion mutation fixture) |
| L2 | The core's composer requirements do not include any of chatom's own feature packages | Reading the core's `composer.json` `require` section → expect `0` self-referential entries |
| L3 | A feature package reaches the core only through its declared public surface (contracts, facade, declared extension points) | `tests/Arch/ArchitectureGatesTest.php` checks the `\Internal\` segment and an internal-core mutation fixture |
| L4 | No package writes into another package's tables | `tests/Arch/ArchitectureGatesTest.php` foreign-table scanner + mutation fixture |
| L5 | Pipeline order and pipe positions are declared and do not depend on which packages happen to be installed | An architecture test asserting deterministic pipe order with two companion packages installed simultaneously |
| L6 | The core boots and passes its own test suite with zero feature packages installed | A dedicated "core alone" Testbench bootstrap, run as its own CI job; its failure blocks release |
| L7 | A consumer is never required to know the internal structure of any installed package — only its public surface | Documentation coverage plus facade/public-API parity review |

## Allowed mechanisms of extension

Every legitimate way a feature package reaches into the core is one of these; anything else is a violation of L3.

| Mechanism | How it's declared | Example |
| --- | --- | --- |
| **Manager / driver** (the five driver axes: broadcast, storage, push, search, presence) | `ChatManager`: `chatom.drivers.{type}` name resolves to a factory; extendable at runtime via `ChatManager::extend()`; fails fast on an unknown name | `Contracts\Drivers\{BroadcastDriver,PushDriver,SearchDriver,StorageDriver}`, `Contracts\Presence\PresenceStore` |
| **Space provider** | An abstract `ChatSpaceProvider` base class, listed by fully-qualified class name in `chatom.spaces[]` (config-cache safe); registrable at runtime via `Chatom::registerSpace()` | A forum space provider extending `ChatSpaceProvider` |
| **Named pipeline positions** | `chatom.pipeline.send_message` (the full base list) plus a channel type's `extra_pipes` plus a space's `pipes()` (append) / `pipeline()` (full replacement); governed by the `MessagePipe` contract | Companion-package pipes anchored `after:<core pipe>` |
| **Extension registry** (document nodes) | `ExtensionRegistry::fromConfig` reading presets plus `chatom.nodes`; each entry names a handler class and a payload class | Built-in document presets; poll and voice-message packages register their own node types |
| **Config-swappable FQCN** | A contract plus a `chatom.<key>` config value naming the implementing class, with a default | `ActorProvider` (`chatom.user.resolver`), id strategy resolution (`chatom.ids.strategies` map plus `chatom.ids.default`) |
| **Repository swap seam** | Repository contracts bound with `bind()` (not `singleton()`), so a non-Eloquent store can replace the default at any time | The core channel/message/reaction/pin/mention repository contracts; attachment repositories belong to attachments |
| **Container tags** | A class constant names the tag; multiple implementations of one role are collected under it | Available as a mechanism; not every axis in the package uses it today, but it is the sanctioned way to add a "list of providers" seam |

## Forbidden forms of coupling

| Form | Why it's forbidden |
| --- | --- |
| **Reaching an unpublished core class** (any type under a module's `\Internal\` namespace) | Breaks L3 — a feature package becomes dependent on an internal detail the core is free to change without regard for semantic versioning |
| **Writing into another package's tables** | Breaks L4 — the table's owner loses control over its own invariants (who writes, and how) |
| **A cross-package foreign key added by another package's migration** (an `ALTER TABLE` against a table it doesn't own) | Breaks the "zero `ALTER`s on core tables" guarantee that lets a consumer upgrade a layer without a schema surprise |
| **Inheriting from a core class that isn't a declared extension point** — overriding a `protected` method instead of composing through a declared contract | Silently bypasses "reach the core only through its public surface" — inheriting from an internal class breaks on any core refactor without warning |
| **Reading another package's configuration directly, bypassing its contract or typed config wrapper** | Breaks configuration predictability — a package reads keys it doesn't own and has no way to learn when their shape changes |

## Exceptions require three things at once

A silent exception to any invariant above is not permitted. An exception is only legitimate when it carries, together:

1. **An ADR** stating which invariant is being broken, why, and what the alternative would cost.
2. **A decision record** cross-referencing the ADR.
3. **An explicit allowlist entry in the architecture test** — the test keeps catching every *other* violation of the same invariant; it is never simply disabled.

D21/D22 replace the Reactions pilot bridges and implementer-public prefix lists with feature modules and the `\Internal\` boundary. The architecture suite checks module placement, duplicate short type names (except the root/facade `Chatom` pair), and L3 imports with negative controls. Missing any of the three requirements above means a new exception violates the layering rule.

## See also

- [Core boundary](./core-boundary) — what the core and companion packages actually contain, which this page's rules protect.
- [Package structure](./structure) — the composer graph and namespace scheme these invariants are checked against.
- [Design philosophy](./philosophy) — why extensibility is treated as something that must be proven, not asserted.
