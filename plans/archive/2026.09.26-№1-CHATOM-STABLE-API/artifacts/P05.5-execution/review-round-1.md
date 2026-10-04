**review: cursor/grok-4.7 GREEN**

Validation is still pending. This pass found no concrete source defect in the lifecycle change.

The live tree matches the widened P05.5 rules. `ChatManager` and `Chatom` are scoped. `DefinitionsLoader`, `SpaceDefinitions`, `SpaceTransactions`, `Authorizer`, `ChannelPolicies`, and `IdStrategyResolver` are `bind`. `EventFamilyRegistry` is a readonly singleton built by `withDefaults()`, and `EventEnvelope::wrap()` still resolves that registry at the static call. Companion driver factories are container `resolving` callbacks, so each new manager receives them. `IsolatedSpaceDatabase::{register,forget,tearDown}` keep their signatures and delegate to an application `instance()` of `IsolatedSpaceResources`, which `DefinitionsReset` does not drop because `instance()` is not a binding. The HTTP test deletes the temp database after `ChatomConfig::set()` and `forgetScopedInstances()`, which is the regression check for that ownership.

Singleton graphs do not retain `ChatManager` or `Chatom`. The arch walk covers the booted provider set, including the repair registry. `BroadcastDomainEvents` takes `ChatManager` in its constructor, and Laravel's dispatcher stores the class listener and calls `make()` on each dispatch, so the boot-time subscriber is not kept. Queue isolation uses the database worker: `resetScope` runs at the start of every daemon iteration and clears scoped instances and facades, independent of `pcntl`. The restart test calls `queue:restart` from the first job, leaves the second job queued, and runs a second `queue:work`.

`php-api.json` and `docs/reference/public-api.md` both describe the instance registry plus static `withDefaults()`. The extra static delegator in testkit is the signature constraint the owner required.

**Validation, not inferred green**

- Focused lifecycle run, as reported: 15 passed, 639 assertions.
- Golden, as reported: 84 passed, PostgreSQL golden skipped.
- `packages-final.log` was not readable as a finished result here.
- `consumer-final.log` was still on `cell-php84-l13-sqlite-broadcasting` after the webhooks receipt. Optimize/clear had already succeeded on earlier rows in that log.
- A fresh `composer check` was not confirmed in this review.

**What the current tests would miss**

A companion that called `extend()` once on the booted manager, instead of `resolving()`, would not fail the lifecycle tests: they reset scope against the built-in `array` presence driver. The repair string bindings `chatom.repair.verify.*` are outside the `Chatom\` scan; `VerifyOnlyRebuilder` currently takes only a projection code.
