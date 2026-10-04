# P08.4 — Completion Notes

**Result:** closed-green · all four Validation carriers green (receipts in `validation-receipts.json`); independent review deferred by D10.
Run `d35d3414db628a9b15e045825b6735c427869261b180fe68e6ca511b9997cd5f` · executor `claude-code/claude-sonnet-5-5/xhigh` · 2026-10-03.

## Delivered

- `chatom.poll` is a plugin: `PollPlugin` (schema component, `PollTallyRebuilder`, node `chatom.poll` via `PollNode`: `PollCodec`, child-state `PollExtension` + schema component `poll`,
  interactive `PollHandler`). `PollServiceProvider` only calls `Plugins::add` and loads migrations; `definition()` is gone (`SLUG` stays as an alias).
- `chatom.forum` is a plugin (`requires chatom.attachments`, D04): `ForumPlugin` declares config(3), schema, 3 stages, channel type `forum_topic` (readonly `ChannelTypeDefinition`),
  `ForumSpaceProvider`, 3 rebuilders, routes, `chatom:forum:rerank`, `ForumContextHealthCheck` (`forum.context`) and the ten operations. `ForumServiceProvider` merges the `chatom-forum` config,
  binds the schema-component factory, calls `Plugins::add`, loads migrations and publishes the config (`TYPE` and `CONFIG_SECTIONS` stay as aliases).
- Ten operations (`forum.create-topic|accept-answer|cast-vote|flag-post|hide-post|restore-post|resolve-flag|set-subscription|delete-subscription|mark-read`): each has an Authorize stage
  (`AuthorizeCreateTopic`, `AuthorizeAcceptAnswer`, `AuthorizeVote`, `AuthorizeModeration`×4 ops, `AuthorizeSubscription`×2 ops, `AuthorizeRead`) and exactly one Persist stage (the former Action body).
  `create-topic` also has a Validate stage and a receipt policy (`CreateTopicReceipts`, header `X-Idempotency-Key`); accept/hide/restore audit rows are written by `forum.record-audit` after commit.
  The ten Action classes are deleted; controllers resolve records (404) and call `ForumOperations::run/runFor` → `Operations::run()`.
- `ChatSpaceProvider::validate()` (D09) + `ForumSpaceProvider::validate()` → `FORUM_MULTIPLE_CONTEXTS` is a definitions-compile error; `booted`-hook removed.
- Docs: `core-boundary.md` plugin dependency edges (`forum → attachments`), `structure.md`, `layering-rules.md`, `plugins.md`, `features/{forum,poll}.md` (Operations table, `chatom:pipelines`), `advanced/pipelines.md`.
- Tests: `PollPluginTest`, `ForumPluginTest` (9), `ForumOperationsTest` (13: per operation authorized writes the expected rows, unauthorized leaves 0 rows / 0 outbox / 0 receipts; create-topic `replayed`
  and `ReceiptConflictException`), root `SpaceProviderValidationTest` (barrier test).

## Known Deviations

1. **Poll codec.** The spec snippet `NodeDefinition::make('chatom.poll')->storage(...)->interactive(...)` has no codec, which would drop `PollData::rules()` validation (`hasPayload` false). `PollNode` adds `PollCodec` (as voice-message does).
2. **SPI addition D09.** `ChatSpaceProvider::validate(array $spaces)` + one call in `ConfigurationCompiler::compileSpaces` (after `assertStorageIsolation`); `php-api.json` and `public-api.md` regenerated.
3. **Routes.** `packages/forum/routes/api.php` no longer wraps its own prefix/middleware/name group: core loads plugin routes inside its API group (`chatom.` name prefix). Names stay `chatom.forum.*`, URLs and middleware are unchanged.
4. **Authorize vs reauthorize.** Hide/restore keep the `DeleteAnyMessage` re-check on the locked post inside Persist (a TOCTOU defence that cannot run before the lock) in addition to the Authorize stage.
   `create-topic` resolves category/tags inside its Authorize stage because the restricted-tag grant needs them (order of 403/422 identical to before).
5. **Audit after commit.** Accept/hide/restore audit rows moved from "after the transaction in the Action" to the `forum.record-audit` AfterCommit stage: same moment, but a failing recorder is now reported by the observer instead of failing the HTTP call after the commit.
6. **Actor binding.** Every Authorize stage first checks the actor in the command equals the operation actor (`ForumActorGuard`), because `Operations::run()` is public SPI. New behaviour, additive.
7. **`X-Idempotency-Key`** is a new optional request header of `POST forum/topics` (additive, documented); without it nothing changes.
8. **Test expectations changed (all legacy-shape assertions, explained):** `ForumProviderBootTest` (config push of `forum_topic` → plugin graph; host override still wins), `SupportConfigTest`, `ForumSpaceRegistrationTest`
   (idempotent `chatom.spaces` push → one plugin / one space provider), `ForumStructureTest` (Actions → stage classes), `ForumNamedPostgresTest` (ported to operations — **PostgreSQL-gated, not executed here**: no local `postgres` image),
   root: `LegacyBridgeTest` (health checks 3 → 4), `PluginGraphCacheTest`/`PluginOperationTest` (operation owners filtered to the fixture plugin), `ConfigurationCompilerTest` helper (passes the graph stages),
   `PollPresetLayeringTest`, `SchemaDefinitionsIntegrationTest` (plugin schema components excluded), `AllPipelinesGraphTest` + `all.txt` (+44 forum lines; 20 core operations still match the catalog).
9. **Larastan environment (`testbench.yaml`).** On pristine HEAD `d815cce8` (clean worktree, cold cache) `composer analyse` already fails with 3 `Internal error`s (`PollExtension`, `WebhookDelivery`, `ForumSearchRebuilder`):
   Larastan's Testbench app registers no Chatom provider, so companion models cannot resolve their settings. P08.3's green `analyse` came from a warm result cache. A root `testbench.yaml` that registers the Chatom providers makes a cold full run `[OK] No errors`.
10. `composer test:arch` has no `memory_limit` (128M fatal in the Arch suite); the full `composer test` (1G) runs it green. Not changed.
11. Left for P08.5: `LegacyRegistration`/`LegacyBridge` removal, `CompileContext::$providedFeatures`, `PluginRegistrar` ctor/`declarations()` SPI surface (P08.8).

## Review

`review: deferred (D10)`. The owner's `CLAUDE.md` defers independent review to a separate owner-requested session; D10 moved the roadmap's fresh `codex/gpt-6.1-sol/xhigh` review out of `Validation`.

Reviewer attention (findings return as a P08.4 fix branch):
- Stage ordering equivalence per operation — 404 (controller) → 403 (Authorize) → 422/404 (Validate/Persist) as in the Actions; `accept-answer` resolves the post only after the grant.
- `PersistCreateTopic`: the slug-retry loop now runs each attempt in a savepoint inside the operation transaction (`SpaceTransactions::run`); first post is sent by a nested `message.send`.
- `PersistHidePost`/`PersistRestorePost`: nested `MessageTransitions::lock/update` inside the operation transaction.
- Replay of `create-topic` answers `201` with the earlier topic; the receipt intent covers title/body/content/mode/category/tags.
- `ForumCompanionContext::assertCompiled` derives the topic table from the frozen forum space (`table('topics')`), peers claim it through `tableOverrides()`.

## Validation (current evidence in `checks/`)

`E1`–`E4.log` are the four declared Validation carriers in order (contract evidence ids E16–E19 in `validation-receipts.json`: E1→E16 poll, E2→E17 forum, E3→E18 pipelines, E4→E19 check/test/packages/clients), run verbatim (exit 0 each; `exit-codes.txt`). `composer test` inside carrier 4 is the invocation at the end of `composer check` (same command, same tree).
Supplementary: `composer test:golden` 84 passed, Arch suite 111 passed, `scripts/docs-claim-gate.php` ok, `scripts/phpstan-baseline-guard.php` ok.
