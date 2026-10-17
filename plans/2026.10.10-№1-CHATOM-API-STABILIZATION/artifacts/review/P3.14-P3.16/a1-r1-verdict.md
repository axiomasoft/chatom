# A1 round 1 — P3.14 + P3.16 — verdict FAIL (8 findings: 4 confirmed + fixed, 4 not fixed)

Reviewer: Grok 4.7 / high, session `01a14113-219c-75d3-b625-5debf5154187` (jsonl `a1-r1.jsonl`, exit 0, 1451 s). Route proof: `~/.grok/sessions/…/updates.jsonl` `modelId: grok-4.7`.
Raw result: `a1-r1-raw.md`.

| # | Sev | Finding | Executor decision |
|:-:|:-:|:--|:--|
| 1 | High | `$bindings`/`$singletons` through a trait or parent bypass the gate | CONFIRMED (gap in rule). Fixed: provider must extend `ServiceProvider` directly and use no trait. Negative controls red without fix. |
| 2 | High | `offerInactiveSpace()` body unchecked | CONFIRMED. Fixed: body may only call `$this->app->bound/make/instance` and `is_array`. |
| 3 | High | 2nd arg of `Plugins::module` not part of decision | CONFIRMED. Fixed: `$this->app` + `<Name>Plugin::class` in `<Name>ServiceProvider`. |
| 4 | Med | `Plugins::add` via alias; deferred via parent | CONFIRMED. Fixed: NameResolver before the rules; parent rule from #1 covers deferred-through-parent. |
| 5 | Med | JS gate skips `__tests__` (forum test imports `@axiomasoft/chatom/poll/vue`) | NOT A DEFECT of the gate: tests belong to the root Composition suite (target-structure rule 8, comment in scanner); the import itself is the known owner finding recorded in P3.16 finish. Recommendation only. |
| 6 | Med | route names from `['as' => …]`, `names()`, `resource()` | Recommendation: no such construct in `packages/core`; gate would need a route-name resolver. Not fixed (≤1 fix per track). |
| 7 | Low | foreign table via constant/variable/`Schema::connection()` | Recommendation: live steps use literals of their own tables. |
| 8 | Low | `freshLoader` leaves Container/Facade on the second app | REJECTED: same as Laravel's `ConfigCacheCommand::getFreshConfiguration`; the command ends the process right after. |

Fix: see commit with `ProviderLifecycleRules.php` + `ModuleProviderLifecycleTest.php`; `ModuleProviderLifecycleTest` 22/22 green, 7 new cases red without the fix (stash proof).
