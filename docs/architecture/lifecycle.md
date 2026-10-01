---
title: Container lifecycle
description: Binding lifetimes, immutable definitions, and request and daemon job isolation.
---

# Container lifecycle

The compiled `RuntimeDefinitions` and the event family registry belong to the application. Driver instances and the public `Chatom` root belong to the current request or queue job. Resetting a scope replaces both roots while keeping the same immutable definitions.

| Lifetime | Bindings | Rule |
| --- | --- | --- |
| `singleton` | `RuntimeDefinitions`, `SpaceRegistry`, `CapabilityRegistry`, `Capabilities`, `EventFamilyRegistry`, recorders, `Signals`, `Audits`, repair registry | Share immutable definitions and stateless collaborators. Constructors must not capture request, config repository, container/application, auth guard/factory, or session objects. A singleton object graph must not retain a scoped object. |
| `scoped` | `ChatManager`, `Chatom` and its `chatom` alias | Cache drivers and orchestration collaborators for one lifecycle. The manager may hold the current container to build drivers. |
| `bind` | Typed settings, `ChannelTypeRegistry`, `ExtensionRegistry`, `IdStrategySettings`, repositories, driver contracts, `DefinitionsLoader`, `SpaceDefinitions`, `SpaceTransactions`, `Authorizer`, `ChannelPolicies` | Resolve from the current container. Settings are references into the single immutable definitions object. |

`Chatom` holds realtime collaborators which capture `ChatManager` and `PresenceStore`. Sharing the public root as a singleton would keep those objects alive across jobs, even when the container forgets the scoped manager. The root therefore uses the same scope as its drivers. Container-resolving adapters use `bind` so that they do not pin an earlier container or its collaborators.

Companions register driver factories through container resolving callbacks. Those callbacks apply to every new manager. Register custom factories in the same way if they must remain available after a scope reset; calling `extend()` on a resolved manager changes that scope only.

Package source has no static properties. The readonly `EventFamilyRegistry` indexes constructor-provided families; its stateless `withDefaults()` factory builds the standard table. The existing static `EventEnvelope::wrap()` interface resolves the immutable registry at the call boundary.

Laravel's daemon worker resets scoped instances and facade resolutions between jobs. The queue tests use the database queue and `queue:work --stop-when-empty --max-jobs=2`, retain object references to prove identity, and exercise realtime state through the public root. The restart test signals `queue:restart` from the first job, checks that the second remains queued, then starts a worker again and compares definition digests.

The HTTP test sends a message as one actor, resets scoped instances and facade resolutions, and queries a separate space as another actor. It also checks that the second scope cannot observe the first scope's in-memory presence. Persistent cache or Redis presence intentionally survives request scopes; the isolation assertion uses the built-in array driver.

Testkit keeps temporary database ownership in an application-owned `IsolatedSpaceResources` object. Its existing static database entrypoints delegate to that object. Ownership survives both configuration and scope resets until explicit teardown, which purges connections and deletes the recorded files or schemas. A new application receives a new resource owner.

Provider registrations are checked against explicit publish groups, commands, configuration sections, and optimize hooks. Core publish groups use `chatom-<kind>`; companions use `chatom-<package>-<kind>`.

Every available artifact-consumer matrix row compares smoke output, compiled definition digest, and settings count before `optimize`, under all Laravel caches, and after `optimize:clear`. The test verifies that the Chatom cache is created and removed by those commands.

These checks cover the container contract and real Laravel consumers. Actual Octane smoke validation is scheduled for PLAN3.P14.
