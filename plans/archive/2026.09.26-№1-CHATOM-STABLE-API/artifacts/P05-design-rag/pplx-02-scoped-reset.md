# pplx-02 — scoped instances reset: queue worker / Octane (perplexity-web search, 2026-09-27)

**Запрос:** Laravel queue worker scoped singleton reset: does the queue worker call forgetScopedInstances before each job, and does Octane flush scoped instances per request? Container::scoped and forgetScopedInstances API Laravel 12

**Ответ (дословно):**

Yes—Laravel 12 resets scoped instances at both lifecycle boundaries, but the mechanics differ slightly.

## Queue worker

In the queue:work daemon loop, Laravel calls the worker's optional resetScope callback once per loop iteration, before fetching the next job. Laravel's queue service provider wires that callback to clear scoped container instances, so a long-lived worker gets fresh scoped() instances for each job.
One nuance: it runs before the next job is fetched—not in a finally block after the previous job. In normal daemon operation, that is the per-job reset point. Also, runNextJob() does not itself invoke this callback; the reset is in the daemon loop.

## Octane

Octane flushes scoped instances between operations/requests through its FlushTemporaryContainerInstances listener, which calls forgetScopedInstances(). Octane's Laravel 12 docs also describe scoped bindings as being flushed when an Octane worker begins a new request lifecycle.

## Laravel 12 API

Container::scoped($abstract, $concrete) registers a binding that is cached for the current lifecycle, rather than for the entire worker lifetime. Container::forgetScopedInstances(): void clears those cached instances; it does not remove the scoped bindings themselves, so they can be resolved again as fresh instances.
```
$this->app->scoped(CurrentTenant::class, fn ($app) => new CurrentTenant); $this->app->forgetScopedInstances(); // next resolution creates a fresh instance
```
So for state that should be shared within one job/request but must not leak into the next, scoped() is the intended binding; a plain singleton() remains shared across the worker's lifetime unless explicitly forgotten.

**Источники:** github.com/laravel/framework/blob/12.x/src/Illuminate/Queue/Worker.php; laravel.com/framework/docs/12.x/container

**Первичная проверка:** `http-01-laravel-sources.md` §3 (12.x и 13.x: `resetScope` в daemon-цикле, `runNextJob` без сброса).
