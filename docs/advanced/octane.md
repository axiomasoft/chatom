---
title: Octane and long-running workers
description: Which chatom services live for the whole process and which are rebuilt per request or job, and what that means under Octane, queue workers and Swoole-style runtimes.
---

# Octane and long-running workers

<!-- source: packages/core/src/ChatomServiceProvider.php, packages/core/src/Configuration/Internal/Services/DefinitionsReset.php -->

Octane, `queue:work` and `schedule:work` keep one PHP process alive across many requests or jobs. What survives between them is decided by the container bindings chatom registers. This page lists them. chatom ships **no Octane-specific listener** and registers no Octane event hooks; it relies on the standard Laravel container lifecycle, in which scoped bindings are flushed after every request, task or queued job.

## Lives for the whole process

These are registered with `singleton()` and are built once per worker:

| Binding | Holds |
| --- | --- |
| `RuntimeDefinitions` | The compiled configuration: plugin graph, spaces, pipelines, schema and capabilities. It is read from the definitions cache when one exists. |
| `SpaceRegistry`, `CapabilityRegistry`, `Capabilities` | Views over the compiled definitions. |
| `EventFamilyRegistry` | The registered event families. |
| `Signals`, `Audits` and their recorders | The telemetry and audit recorders chosen in `chatom.operations`. |

All of them are immutable after compilation. Nothing in them is per-request state, so sharing them between requests is safe.

**Consequence:** a worker compiles the definitions when it first needs them and keeps them. Changing `config/chatom.php`, enabling a plugin or adding a space takes effect only in workers started after the change. Restart or reload workers on deploy (`php artisan octane:reload`, `php artisan queue:restart`) and rebuild the cache first:

```sh
php artisan chatom:optimize
```

Cached definitions are used only when their fingerprint matches the current configuration, so a stale cache is ignored rather than trusted.

## Rebuilt per request or job

These are registered with `scoped()` and are discarded when Laravel flushes scoped instances:

| Binding | Why it is scoped |
| --- | --- |
| `ChatManager` | It resolves and caches drivers (broadcast, storage, search, push, presence). A driver may hold a connection or per-request configuration, so each request gets its own. |
| `Chatom` (the facade's service) | It builds services that capture the scoped drivers, so it is rebuilt together with them. |

Everything else — services, repositories, policies, the operation runner — is a plain `bind()` and is created on demand. A custom driver or a plugin service you register should follow the same rule: keep request data in a scoped or per-call object, never in a property of a singleton.

## Rules for your own code

- Do not cache an `Actor`, a request, a channel model or a `Chatom` instance in a static property or a singleton. Resolve them per call.
- Register custom drivers through the `ChatManager` factory so they are scoped with it.
- In tests that change configuration after boot, use `Chatom\Configuration\Testing\ChatomConfig`, which resets the resolved chatom instances. `DefinitionsReset` exists for tests and tooling only; do not call it in production code.

## What is not guaranteed

chatom does not reset or monitor state outside its own container bindings. Octane concurrency limits, memory growth of your own services and database connection pooling stay your responsibility. Where this page does not say a thing is safe, do not assume it.

## Related

- [Run workers](/how-to/run-workers)
- [Performance](/advanced/performance)
