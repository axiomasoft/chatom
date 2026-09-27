# pplx-11 — perplexity search, 2026-09-26

**Query:** Laravel Octane package compatibility checklist: singleton state leakage, scoped bindings, static properties, config snapshot, how to test a package for Octane safety (Testbench), queue worker long-running process

**Answer (verbatim):**

Treat every service that survives beyond one request or job as potentially shared state. A package is Octane-safe when request- or job-specific data cannot leak into the next lifecycle, while genuinely immutable boot-time configuration may persist.

## State and bindings

- Singletons: Keep them stateless, or restrict their state to immutable, process-wide data. A singleton that stores the current user, tenant, request, locale, authorization result, or per-operation cache can expose that data to later requests.
- Scoped bindings: Bind services that hold request/job-specific state with $app->scoped(...). Laravel flushes scoped instances at the start of each Octane request or queue job lifecycle. A transient binding (bind) is also suitable when a fresh instance is needed on each resolution.
- Static properties and globals: Avoid mutable static properties, static arrays, and global registries for request data. They outlive container scopes, and Octane does not automatically reset application-defined global state.
- Captured dependencies: Be cautious about injecting the container, request, or configuration repository into a long-lived service’s constructor. The service can retain an old instance or stale request/configuration view. Prefer resolving the current value when needed, using a resolver closure, or using a scoped service.
- Caches and callbacks: Check static caches, singleton-owned arrays, registered callbacks/macros, and event listeners for per-request additions or captured request objects. Resetting these manually can work, but avoiding mutable process-wide state is usually safer.
A rough design rule: persist definitions; scope context. For example, a singleton may hold an immutable client configuration, but tenant or authenticated-user context belongs in a request/job-scoped service.

## Configuration snapshot

There are two different cases:
- Boot-time package configuration: Reading package config while registering services is usually appropriate when those values are intended to remain fixed for the worker’s lifetime.
- Runtime-changing config: A singleton that captures the config repository or copies values into constructor properties will not necessarily see later changes. If runtime config changes are supported, resolve the current value when the operation runs, or document that changes require worker reloads. Laravel’s Octane docs specifically warn about stale configuration-repository injection into long-lived objects.
Test the package’s intended contract explicitly: either configuration is a worker-start snapshot, or the service must observe changes within a worker. Don’t leave that behavior accidental.

## Testbench strategy

Testbench gives package tests a booted Laravel application, making it useful for testing service-provider registration and container behavior. It does not, by itself, prove that a real Octane worker correctly resets state between HTTP requests.
A practical test plan:
- Boot the package through its provider. Use Orchestra\Testbench\TestCase; register the package provider using the version-appropriate Testbench hook. Assert bindings, defaults, and configuration publishing/merging.
- Test scope semantics. Resolve a scoped service twice in one simulated lifecycle and verify identity; begin a fresh lifecycle and verify a new instance. Also verify singleton behavior is intentional.
- Write a two-lifecycle leakage test. In lifecycle A, set a distinctive tenant/user/request-derived value through the package API. In lifecycle B, assert it is absent and that the service uses B’s context—not A’s.
- Test statics separately. Run two operations in the same PHP process and assert mutable static registries or caches do not retain request-specific data. A test that creates a fresh application/process for every case can hide this class of defect.
- Test config behavior. Change a relevant config value between lifecycles and assert the documented behavior: either the value updates, or the package’s documented snapshot requires a worker restart.
- Add a real-worker smoke test when practical. Send sequential requests to a test app under Octane and verify the same isolation properties. This validates integration behavior that ordinary Testbench tests may not exercise.
For lifecycle tests, avoid assuming that merely calling refreshApplication() reproduces Octane’s exact request reset sequence. Use the actual lifecycle mechanism available in the Laravel/Octane versions you support, and keep at least one integration test against a running Octane worker for release-critical packages.

## Queue workers

Queue workers have the same long-lived-process hazard: application state stays in memory, and application-defined static state is not automatically reset between jobs. Laravel’s scoped bindings are designed to flush at each request/job lifecycle, so test the package’s stateful services in both contexts.
Also account for deployment behavior: running workers do not automatically load changed code. Laravel recommends gracefully restarting them with php artisan queue:restart, with a process manager restarting exited workers.

## Release gate

Before calling the package Octane-safe, verify:
- No request/job context is retained in singleton properties, static state, globals, or callbacks.
- Context-dependent services use scoped or transient lifetimes as appropriate.
- Constructor-captured request/container/config dependencies cannot go stale.
- Tests run sequential lifecycles in one process and check for cross-lifecycle leakage.
- Configuration snapshot versus dynamic behavior is documented and tested.
- Queue-job lifecycle and worker-restart behavior are covered where relevant.
This is a checklist, not a guarantee that every package has identical lifecycle behavior across Laravel and Octane versions. Pin your supported version matrix and run the worker-level test against those versions.

Sources:
1. laravel.com/framework/docs/container
2. laravel.com/framework/docs/12.x/octane
3. laravel.com/framework/docs/10.x/octane
4. github.com/orchestral/testbench
5. laravel.com/framework/docs/queues
