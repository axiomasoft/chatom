You are the independent reviewer for Chatom P08.9. Review this bounded final implementation, read-only. Owner explicitly chose Grok 4.7 high. Executor is Codex/gpt-6.1-sol/high. You have a fresh context and no tools; use the packet below. Report demonstrated defects with severity Blocker/Major/Minor, exact path+line, concrete trigger/consequence, evidence, proposed repair. Optional preferences are Nits and never block. Focus queues/after-commit, idempotency/retries, typed actor identities, loop bounds, schema ownership/public SPI, config compilation and test behavior. Do not invent architecture requirements. Known accepted scope: no durable inbox (commit/dispatch gap), no native streaming or external LLM API, plain typed mentions until P10.1. Public SPI here is pre-RC new API; additions to AgentReply intentionally implement planned draft/revise and return MessageId. Do not demand wire changes excluded until P10.1. A revoked member must not SEND (Messages authorization); user-defined handler external effects are caller responsibility and explicitly not idempotent. Return a clear verdict GREEN or findings:N with acceptance-blocking findings distinguished. If packet lacks proof, explain uncertainty without guessing. Answer in Russian or English.

Validation executed: PHP8.4; composer check exit0 (Pint, PHPStan, Rector, docs generators, root Pest1062passed37skipped5182assertions); affected tests19passed107assertions; composer test:packages all9suites1231passed33skipped plus deps scans; standalone composer install exit0 and test10passed38assertions; api manifest3passed23assertions. Skips are preexisting conditional infrastructure suites. No TypeScript changes.

### plans/2026.09.27-№1-CHATOM-RC1/phases/P08/P08.9.md
### P08.9 — Agent SPI (боты-участники) + пример бота из отдельной таблицы

**Intent:** Модуль `Chatom\Agents` становится рабочим SPI: агенты регистрируются `PluginRegistrar::agent(AgentDefinition)`, after-commit стадия
`agents.trigger` по `TriggerPolicy` ставит queued-обработчик, ответ идёт только через операцию send (членство, pipeline, receipts) с
поэтапным draft → revise; анти-цикл (origin, глубина, идемпотентность). Доказательство — `examples/echo-bot`: таблицы `users` и `bots`
с совпадающими id в одном канале, бот отвечает на mention, два бота не зацикливаются.

**Why:** `PLAN2.D31` п.4–5; `PLAN2.P06` §6 (`agents.trigger` AfterCommit `->after('core.dispatch-events')`); E7, E8, E13; сейчас `Agents\Contracts\*` — стабы без
реестра и диспетчеризации (`research/P08-design.md` §3.4). Frontier/high: новая публичная точка расширения, асинхронность.

**Scope Included:**
- `Agents\Data\AgentDefinition` (§Ex-11), `PluginRegistrar::agent()`, проверки графа: `actorType` зарегистрирован `ActorProvider` вида `ActorKind::Agent`, handler/trigger классы, дубль actorType.
- `AgentReply` → `send(): MessageId`, `draft(): MessageId`, `revise(MessageId, string)`; реализация через `Messages` API (send/edit), idempotency key `agent:<actorType>:<agentId>:<trigger message id>[:<n>]`.
- Стадия `agents.trigger` (AfterCommit, `->for('message.send')->after('core.dispatch-events')`), встроенные политики `MentionTrigger`, `DirectChannelTrigger`, `ChannelTypeTrigger`, `CommandTrigger`.
- Job `Agents\Internal\Jobs\RunAgentHandler` (`ShouldQueue`, `ShouldBeUnique`, `uniqueId` = агент + id триггерного сообщения, `$uniqueFor`, `afterCommit()`); глубина цепочки — факт контекста + `extra_data` ключ `chatom.agent.depth` (вариант (a) §4.9).
- Анти-цикл: `origin == Agent` не триггерит, кроме явного allowlist `AgentDefinition` (по умолчанию пусто); `depth > maxDepth` → стоп + метрика `agents.loop_stopped`.
- `examples/echo-bot/**` (Composer path, namespace `Acme\EchoBot\`): компонент схемы `bots`, `BotActorProvider` (`type: bot`, `ActorKind::Agent`), `EchoHandler`; тесты — testkit `AgentScenario`.
- Testkit: `packages/testkit/src/Scenarios/AgentScenario.php` (users+bots с совпадающими id; mention → ответ; два бота → по одному ответу; повтор job → 0 новых сообщений).
- Docs: `docs/advanced/agents.md` («Building a bot»: SPI, триггеры, анти-цикл, draft→revise, ограничения: нет durable inbox — риск E8).

**Scope Excluded:** LLM/botkit мосты; нативный стриминг (E13 — SPI не закрывает путь); typing/presence агентов сверх существующих контрактов; wire `origin`/`chatomactor` (P10.1).

**Inputs:** `research/P08-design.md` (§3.4, §4.9, §5 D-P08-15, §6) · `research/P08-design-rag.md` (E7, E8, E13) · `artifacts/P08-design/examples.md` (§Ex-11) ·
`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/decisions/D31-actors-agents-accepted.md` · `phases/P08/P08.8.state.md` · `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/research-rag/pplx-16-bot-actors.md` ·
`artifacts/P08-design-rag/ctx7-02-laravel13-queues.md` · `decisions/D14-p08-9-owner-review-and-spi-details.md`

**Files:** `packages/core/src/Agents/**`; `packages/core/src/Plugins/{PluginRegistrar.php,Internal/**}`; `packages/core/src/ChatomServiceProvider.php`; `packages/core/src/Configuration/Internal/Services/{ConfigurationCompiler,DefinitionsLoader}.php`;
`packages/core/src/Telemetry/Enums/SignalName.php`; `packages/core/resources/contracts/php-api.json`;
`packages/testkit/src/Scenarios/AgentScenario.php`; `examples/echo-bot/**`; `composer.json` (dev path-repo примера); `tests/Feature/Agents/**`; `tests/Integration/Pipelines/{SendPipelineGraphTest.php,message.send.txt,all.txt}`;
`docs/advanced/{agents,pipelines}.md`; `docs/reference/public-api.md`; `docs/.vitepress/config.ts`.

**Required Reads:** 1) `research/P08-design.md` §4.9; 2) `artifacts/P08-design/examples.md` §Ex-11; 3) `packages/core/src/Agents/Contracts/AgentReply.php`; 4) `packages/core/src/Agents/Contracts/AgentTrigger.php`;
5) `packages/core/src/Operations/Pipeline/OperationContext.php`; 6) `packages/core/tests/Feature/Operations/AgentSenderTest.php`; 7) `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/decisions/D31-actors-agents-accepted.md`; 8) `phases/P08/P08.8.state.md`

**Implementation Rules:**
- Ответ агента — только `Messages` API (никаких прямых insert); агент обязан быть членом канала (тот же `NotAMemberException`).
- Job — dispatch после commit; повтор job не создаёт сообщений (receipt `replayed`).
- `origin` вычисляется сервером из `ActorKind` типа отправителя; клиент не может его задать.
- Core не зависит от LLM/HTTP-клиентов.

**Code Guidance:** варианты §4.9 (рекомендованы (a)/(a)); сигнатуры §Ex-11; анти-цикл — E7/E8.

**Validation:**
- `PHP84 php vendor/bin/pest tests/Feature/Agents` → passed: mention → 1 ответ `echo: <text>`; direct-канал → ответ; не-член → `NotAMemberException`, 0 сообщений; два бота упоминают друг друга → ровно по 1 ответу и метрика `agents.loop_stopped` либо отсутствие триггера по origin; повтор job → 0 новых; rollback send → job не поставлен; draft → revise увеличивает `revision`.
- `(cd examples/echo-bot && COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q && composer test)` → passed (`AgentScenario`: `users.id=1` и `bots.id=1` в одном канале различимы).
- `PHP84 composer check` → exit 0; `PHP84 composer test` → passed; `PHP84 composer test:packages` → passed; `PHP84 composer test:api-manifest` → passed.
- Independent review: owner-selected `xai/grok-4.7` high (D14); fresh context, reviewer model ≠ executor; вход — этот item, diff, вывод Validation;
  строка `review: <provider>/<model> <GREEN|findings:N>` в Completion Notes.

**Deliverables:** рабочий Agent SPI, встроенные trigger-политики, анти-цикл, `examples/echo-bot`, `AgentScenario`, «Building a bot».

### plans/2026.09.27-№1-CHATOM-RC1/decisions/D14-p08-9-owner-review-and-spi-details.md
---
id: D14
date: 2026-10-03
status: accepted
item: P08.9
items: [P08.9]
supersedes: []
superseded_by: null
---
# D14 — P08.9 owner-selected review and Agent SPI implementation details

**Actor:** owner (review model) + author-choice within P08.9 (implementation details).
**Owner instruction:** «ревью делай на grok 4.7».

## Solution

The independent read-only review uses `xai/grok-4.7`, high effort, in a fresh context, with the item, scoped implementation and Validation evidence. This explicit selection supersedes the advisory reviewer model in the execution sheet for P08.9 only. It grants neither a phase audit nor successor implementation.

The included integration needs the definitions compiler/loader to install the built-in `agents.trigger` stage and validate actor providers before using cached definitions. The stage is an immutable contributed stage after `core.dispatch-events`: the existing core-chain compiler reserves `core.*`, while the specified stage name is `agents.trigger`. Duplicate stage ids remain rejected. The signal catalog adds `agents.loop_stopped`; generated API/pipeline references and the two existing pipeline snapshots follow their source changes.

`AgentDefinition::allowedAgentOrigins` is a list of registered agent actor types, empty by default. Depth lives in message extra data and an operation-local fact; human sends reset depth to zero. The receiving limit bounds the next reply depth. The queued job retains the original immutable trigger, including the source space; its uniqueness key hashes the space/typed agent/message tuple. Receipt keys keep the specified readable form until they exceed 128 bytes, then use an `agent:` SHA-256 form.

A draft is an ordinary send. Revise only targets ids returned by the reply port, uses the current expected revision, and skips an already-identical document. Existing `AgentReply::edit()` remains an alias to preserve the previous call surface. Retry output and send order must be deterministic; there is no durable handler inbox or receipt for external effects or changing intermediate revisions.

The existing document mention contract is human `userId`; P10.1 owns wire changes. This item implements exact typed text mentions `@bot:1` without changing that document contract. The example host maps the logical schema table `bots` to physical `bots`, beside its independently owned `users` table. Root dev autoload exposes the example source/fixture only for monorepo tests; standalone Composer installs exercise the example independently.

## Why

The owner explicitly selected the reviewer. These implementation choices complete the accepted SPI using the existing pipeline, typed identities and receipts, without adding a durable inbox, a streaming protocol or another core schema column.

### TRACKED DIFF (bounded product scope only)
diff --git a/composer.json b/composer.json
index 03eed006..bbd250e7 100644
--- a/composer.json
+++ b/composer.json
@@ -38,14 +38,21 @@
     },
     "autoload-dev": {
         "psr-4": {
-            "Chatom\\Tests\\": "tests/"
+            "Chatom\\Tests\\": "tests/",
+            "Acme\\EchoBot\\": "examples/echo-bot/src/",
+            "Acme\\EchoBot\\Tests\\": "examples/echo-bot/tests/"
         }
     },
     "repositories": [
         {
             "type": "path",
             "url": "examples/*",
-            "options": { "versions": { "acme/chatom-badge": "1.0.0-rc.1" } }
+            "options": {
+                "versions": {
+                    "acme/chatom-badge": "1.0.0-rc.1",
+                    "acme/chatom-echo-bot": "1.0.0-rc.1"
+                }
+            }
         },
         {
             "type": "path",
diff --git a/docs/.vitepress/config.ts b/docs/.vitepress/config.ts
index 78d20706..c2556fa2 100644
--- a/docs/.vitepress/config.ts
+++ b/docs/.vitepress/config.ts
@@ -105,6 +105,7 @@ const sidebar: DefaultTheme.SidebarItem[] = [
     items: [
       { text: 'Extending chatom', link: '/advanced/extending' },
       { text: 'Writing a plugin', link: '/advanced/plugins' },
+      { text: 'Building a bot', link: '/advanced/agents' },
       { text: 'Schema lifecycle', link: '/advanced/schema' },
     ],
   },
diff --git a/docs/advanced/pipelines.md b/docs/advanced/pipelines.md
index 00c922f9..042c5d1b 100644
--- a/docs/advanced/pipelines.md
+++ b/docs/advanced/pipelines.md
@@ -122,6 +122,7 @@ message.send  project  core.attach-nodes  Chatom\Messages\Internal\Pipeline\Atta
 message.send  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
 message.send  after_commit  core.notify-offline  Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers
 message.send  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
+message.send  after_commit  agents.trigger  Chatom\Agents\Internal\Pipeline\TriggerAgents
 node.act  authorize  core.authorize-interaction  Chatom\Documents\Internal\Pipeline\AuthorizeInteraction
 node.act  validate  core.resolve-node  Chatom\Documents\Internal\Pipeline\ResolveNode
 node.act  lock  core.lock-channel  Chatom\Documents\Internal\Pipeline\LockMessageChannel
diff --git a/docs/reference/public-api.md b/docs/reference/public-api.md
index cc198d7e..e5df3a70 100644
--- a/docs/reference/public-api.md
+++ b/docs/reference/public-api.md
@@ -2835,8 +2835,10 @@ interface
 
 Methods:
 
+- `draft(string $body): \Chatom\Messages\Data\MessageId`
 - `edit(\Chatom\Messages\Data\MessageId $message, string $body): void`
-- `send(string $body): void`
+- `revise(\Chatom\Messages\Data\MessageId $message, string $body): void`
+- `send(string $body): \Chatom\Messages\Data\MessageId`
 
 ### `Chatom\Agents\Contracts\AgentTrigger` <Badge text="since 1.0" />
 
@@ -2846,12 +2848,72 @@ Properties:
 
 - `readonly \Chatom\Actors\Data\ActorRef $agent`
 - `readonly \Chatom\Channels\Data\ChannelId $channel`
+- `readonly string $channelType`
+- `readonly int $depth`
 - `readonly \Chatom\Messages\Data\MessageView $message`
 - `readonly \Chatom\Spaces\Data\SpaceId $space`
 
 Methods:
 
-- `__construct(\Chatom\Spaces\Data\SpaceId $space, \Chatom\Channels\Data\ChannelId $channel, \Chatom\Messages\Data\MessageView $message, \Chatom\Actors\Data\ActorRef $agent)`
+- `__construct(\Chatom\Spaces\Data\SpaceId $space, \Chatom\Channels\Data\ChannelId $channel, \Chatom\Messages\Data\MessageView $message, \Chatom\Actors\Data\ActorRef $agent, string $channelType = 'messaging', int $depth = 0)`
+
+### `Chatom\Agents\Data\AgentDefinition` <Badge text="since 1.0" />
+
+final readonly class
+
+Properties:
+
+- `readonly string $actorType`
+- `readonly array $allowedAgentOrigins`
+- `readonly string $handler`
+- `readonly int $maxDepth`
+- `readonly string $trigger`
+
+Methods:
+
+- `__construct(string $actorType, string $handler, string $trigger, int $maxDepth = 3, array $allowedAgentOrigins = [])`
+
+### `Chatom\Agents\Triggers\ChannelTypeTrigger` <Badge text="since 1.0" />
+
+final readonly class
+
+Implements `Chatom\Agents\Contracts\TriggerPolicy`.
+
+Methods:
+
+- `__construct(string $channelType)`
+- `shouldTrigger(\Chatom\Agents\Contracts\AgentTrigger $trigger): bool`
+
+### `Chatom\Agents\Triggers\CommandTrigger` <Badge text="since 1.0" />
+
+final readonly class
+
+Implements `Chatom\Agents\Contracts\TriggerPolicy`.
+
+Methods:
+
+- `__construct(string $command)`
+- `shouldTrigger(\Chatom\Agents\Contracts\AgentTrigger $trigger): bool`
+
+### `Chatom\Agents\Triggers\DirectChannelTrigger` <Badge text="since 1.0" />
+
+final readonly class
+
+Implements `Chatom\Agents\Contracts\TriggerPolicy`.
+
+Methods:
+
+- `shouldTrigger(\Chatom\Agents\Contracts\AgentTrigger $trigger): bool`
+
+### `Chatom\Agents\Triggers\MentionTrigger` <Badge text="since 1.0" />
+
+final readonly class
+
+Implements `Chatom\Agents\Contracts\TriggerPolicy`.
+
+Methods:
+
+- `shouldTrigger(\Chatom\Agents\Contracts\AgentTrigger $trigger): bool`
 
 ### `Chatom\Attributes\Spi` <Badge text="since 1.0" />
 
@@ -3874,6 +3936,7 @@ Properties:
 Methods:
 
 - `__construct(string $plugin)`
+- `agent(\Chatom\Agents\Data\AgentDefinition $agent): \self`
 - `capability(\Chatom\Capabilities\Data\CapabilityDefinition $capability): \self`
 - `channelType(string $key, \Chatom\Channels\Data\ChannelTypeDefinition $type): \self`
 - `commands(string ...$commands): \self`
@@ -4217,6 +4280,7 @@ Enum cases:
 - `ProjDrift = 'SIG-PROJ-DRIFT'`
 - `RecoveryFail = 'SIG-RECOVERY-FAIL'`
 - `Corr = 'SIG-CORR'`
+- `AgentsLoopStopped = 'agents.loop_stopped'`
 - `AfterCommitFail = 'SIG-AFTER-COMMIT-FAIL'`
 
 ### `Chatom\Telemetry\Signals` <Badge text="since 1.0" />
diff --git a/packages/core/resources/contracts/php-api.json b/packages/core/resources/contracts/php-api.json
index bbcbbe1e..d8e9ba16 100644
--- a/packages/core/resources/contracts/php-api.json
+++ b/packages/core/resources/contracts/php-api.json
@@ -130,8 +130,10 @@
             "spiKind": "call",
             "since": "1.0",
             "methods": {
+                "draft": "draft(string $body): \\Chatom\\Messages\\Data\\MessageId",
                 "edit": "edit(\\Chatom\\Messages\\Data\\MessageId $message, string $body): void",
-                "send": "send(string $body): void"
+                "revise": "revise(\\Chatom\\Messages\\Data\\MessageId $message, string $body): void",
+                "send": "send(string $body): \\Chatom\\Messages\\Data\\MessageId"
             }
         },
         "Chatom\\Agents\\Contracts\\AgentTrigger": {
@@ -146,11 +148,13 @@
             "properties": {
                 "agent": "readonly \\Chatom\\Actors\\Data\\ActorRef",
                 "channel": "readonly \\Chatom\\Channels\\Data\\ChannelId",
+                "channelType": "readonly string",
+                "depth": "readonly int",
                 "message": "readonly \\Chatom\\Messages\\Data\\MessageView",
                 "space": "readonly \\Chatom\\Spaces\\Data\\SpaceId"
             },
             "methods": {
-                "__construct": "__construct(\\Chatom\\Spaces\\Data\\SpaceId $space, \\Chatom\\Channels\\Data\\ChannelId $channel, \\Chatom\\Messages\\Data\\MessageView $message, \\Chatom\\Actors\\Data\\ActorRef $agent)"
+                "__construct": "__construct(\\Chatom\\Spaces\\Data\\SpaceId $space, \\Chatom\\Channels\\Data\\ChannelId $channel, \\Chatom\\Messages\\Data\\MessageView $message, \\Chatom\\Actors\\Data\\ActorRef $agent, string $channelType = 'messaging', int $depth = 0)"
             }
         },
         "Chatom\\Agents\\Contracts\\TriggerPolicy": {
@@ -162,6 +166,92 @@
                 "shouldTrigger": "shouldTrigger(\\Chatom\\Agents\\Contracts\\AgentTrigger $trigger): bool"
             }
         },
+        "Chatom\\Agents\\Data\\AgentDefinition": {
+            "kind": "class",
+            "layer": "spi",
+            "spiKind": "call",
+            "since": "1.0",
+            "modifiers": [
+                "final",
+                "readonly"
+            ],
+            "properties": {
+                "actorType": "readonly string",
+                "allowedAgentOrigins": "readonly array",
+                "handler": "readonly string",
+                "maxDepth": "readonly int",
+                "trigger": "readonly string"
+            },
+            "methods": {
+                "__construct": "__construct(string $actorType, string $handler, string $trigger, int $maxDepth = 3, array $allowedAgentOrigins = [])"
+            }
+        },
+        "Chatom\\Agents\\Triggers\\ChannelTypeTrigger": {
+            "kind": "class",
+            "layer": "spi",
+            "spiKind": "call",
+            "since": "1.0",
+            "modifiers": [
+                "final",
+                "readonly"
+            ],
+            "implements": [
+                "Chatom\\Agents\\Contracts\\TriggerPolicy"
+            ],
+            "methods": {
+                "__construct": "__construct(string $channelType)",
+                "shouldTrigger": "shouldTrigger(\\Chatom\\Agents\\Contracts\\AgentTrigger $trigger): bool"
+            }
+        },
+        "Chatom\\Agents\\Triggers\\CommandTrigger": {
+            "kind": "class",
+            "layer": "spi",
+            "spiKind": "call",
+            "since": "1.0",
+            "modifiers": [
+                "final",
+                "readonly"
+            ],
+            "implements": [
+                "Chatom\\Agents\\Contracts\\TriggerPolicy"
+            ],
+            "methods": {
+                "__construct": "__construct(string $command)",
+                "shouldTrigger": "shouldTrigger(\\Chatom\\Agents\\Contracts\\AgentTrigger $trigger): bool"
+            }
+        },
+        "Chatom\\Agents\\Triggers\\DirectChannelTrigger": {
+            "kind": "class",
+            "layer": "spi",
+            "spiKind": "call",
+            "since": "1.0",
+            "modifiers": [
+                "final",
+                "readonly"
+            ],
+            "implements": [
+                "Chatom\\Agents\\Contracts\\TriggerPolicy"
+            ],
+            "methods": {
+                "shouldTrigger": "shouldTrigger(\\Chatom\\Agents\\Contracts\\AgentTrigger $trigger): bool"
+            }
+        },
+        "Chatom\\Agents\\Triggers\\MentionTrigger": {
+            "kind": "class",
+            "layer": "spi",
+            "spiKind": "call",
+            "since": "1.0",
+            "modifiers": [
+                "final",
+                "readonly"
+            ],
+            "implements": [
+                "Chatom\\Agents\\Contracts\\TriggerPolicy"
+            ],
+            "methods": {
+                "shouldTrigger": "shouldTrigger(\\Chatom\\Agents\\Contracts\\AgentTrigger $trigger): bool"
+            }
+        },
         "Chatom\\Attributes\\Api": {
             "kind": "class",
             "layer": "api",
@@ -3678,6 +3768,7 @@
             },
             "methods": {
                 "__construct": "__construct(string $plugin)",
+                "agent": "agent(\\Chatom\\Agents\\Data\\AgentDefinition $agent): \\self",
                 "capability": "capability(\\Chatom\\Capabilities\\Data\\CapabilityDefinition $capability): \\self",
                 "channelType": "channelType(string $key, \\Chatom\\Channels\\Data\\ChannelTypeDefinition $type): \\self",
                 "commands": "commands(string ...$commands): \\self",
@@ -4985,6 +5076,7 @@
                 "ProjDrift": "SIG-PROJ-DRIFT",
                 "RecoveryFail": "SIG-RECOVERY-FAIL",
                 "Corr": "SIG-CORR",
+                "AgentsLoopStopped": "agents.loop_stopped",
                 "AfterCommitFail": "SIG-AFTER-COMMIT-FAIL"
             },
             "methods": {
diff --git a/packages/core/src/Agents/Contracts/AgentReply.php b/packages/core/src/Agents/Contracts/AgentReply.php
index 55fcc1e6..efa83a9d 100644
--- a/packages/core/src/Agents/Contracts/AgentReply.php
+++ b/packages/core/src/Agents/Contracts/AgentReply.php
@@ -10,7 +10,12 @@ use Chatom\Messages\Data\MessageId;
 #[Spi(kind: Spi::CALL, since: '1.0')]
 interface AgentReply
 {
-    public function send(string $body): void;
+    public function send(string $body): MessageId;
 
+    public function draft(string $body): MessageId;
+
+    public function revise(MessageId $message, string $body): void;
+
+    /** Alias of revise for existing handlers. */
     public function edit(MessageId $message, string $body): void;
 }
diff --git a/packages/core/src/Agents/Contracts/AgentTrigger.php b/packages/core/src/Agents/Contracts/AgentTrigger.php
index b67f8046..d534c2ad 100644
--- a/packages/core/src/Agents/Contracts/AgentTrigger.php
+++ b/packages/core/src/Agents/Contracts/AgentTrigger.php
@@ -18,5 +18,7 @@ final readonly class AgentTrigger
         public ChannelId $channel,
         public MessageView $message,
         public ActorRef $agent,
+        public string $channelType = 'messaging',
+        public int $depth = 0,
     ) {}
 }
diff --git a/packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php b/packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php
index bf547e1a..caaffddd 100644
--- a/packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php
+++ b/packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php
@@ -4,6 +4,7 @@ declare(strict_types=1);
 
 namespace Chatom\Configuration\Internal\Services;
 
+use Chatom\Agents\Internal\Pipeline\TriggerAgents;
 use Chatom\Capabilities\Enums\Capability;
 use Chatom\Capabilities\Internal\CapabilityRegistry;
 use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
@@ -20,6 +21,9 @@ use Chatom\Operations\Internal\Pipeline\CoreOperations;
 use Chatom\Operations\Internal\Pipeline\OperationChain;
 use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
 use Chatom\Operations\Internal\Services\FingerprintVersions;
+use Chatom\Operations\Pipeline\Effects;
+use Chatom\Operations\Pipeline\Phase;
+use Chatom\Operations\Pipeline\StageDefinition;
 use Chatom\Plugins\Internal\CompiledPluginGraph;
 use Chatom\Plugins\Internal\PluginGraphCompiler;
 use Chatom\Schema\Contracts\SchemaComponent;
@@ -73,7 +77,10 @@ final class ConfigurationCompiler
             config: ['models' => $storage->models, 'table_names' => $storage->tables],
             definitions: $plugins->capabilities,
         );
-        $contributed = $context->stages;
+        $contributed = [
+            StageDefinition::make('agents.trigger')->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')->effects(Effects::External)->handledBy(TriggerAgents::class),
+            ...$context->stages,
+        ];
         foreach ($spaces->all() as $space) {
             array_push($contributed, ...$space->stages());
         }
diff --git a/packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php b/packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php
index abbab098..5315be24 100644
--- a/packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php
+++ b/packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php
@@ -4,9 +4,13 @@ declare(strict_types=1);
 
 namespace Chatom\Configuration\Internal\Services;
 
+use Chatom\Actors\Contracts\ActorProvider;
+use Chatom\Actors\Enums\ActorKind;
 use Chatom\Configuration\Contracts\ConfigSection;
 use Chatom\Configuration\Data\CompileContext;
+use Chatom\Configuration\Internal\Settings\ActorSettings;
 use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
+use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
 use Chatom\Plugins\Internal\CompiledPluginGraph;
 use Chatom\Plugins\Internal\PluginGraphCompiler;
 use Chatom\Plugins\Plugins;
@@ -17,6 +21,8 @@ use Illuminate\Contracts\Foundation\Application;
 use Illuminate\Database\ConfigurationUrlParser;
 use Illuminate\Support\Arr;
 use LogicException;
+use ReflectionClass;
+use ReflectionNamedType;
 
 /**
  * The only runtime reader of the framework config repository (besides ServiceProvider::register()).
@@ -88,6 +94,38 @@ final readonly class DefinitionsLoader
             Arr::set($roots, $path, $value);
         }
         $compiled = ConfigurationCompiler::withPluginContributions($this->sections->compile($sections, $roots, $context), $graph);
+        $actorKinds = [];
+
+        if ($graph->agents !== []) {
+            foreach ($compiled->get(ActorSettings::class)->providers as $class) {
+                $parameters = [];
+                foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
+                    $type = $parameter->getType();
+
+                    if ($type instanceof ReflectionNamedType && isset($compiled->settings[$type->getName()])) {
+                        $parameters[$parameter->getName()] = $compiled->settings[$type->getName()];
+                    }
+                }
+                $provider = $this->app->makeWith($class, $parameters);
+                assert($provider instanceof ActorProvider);
+                $actorKinds[$provider->type()] = $provider->kind();
+            }
+            $problems = [];
+            foreach ($graph->agents as $type => $definition) {
+                if (($actorKinds[$type] ?? null) !== ActorKind::Agent) {
+                    $problems[] = "AGENT_ACTOR_PROVIDER {$type} requires a registered ActorKind::Agent provider";
+                }
+                foreach ($definition->allowedAgentOrigins as $origin) {
+                    if (($actorKinds[$origin] ?? null) !== ActorKind::Agent) {
+                        $problems[] = "AGENT_ACTOR_PROVIDER {$origin} in origin allowlist requires an agent provider";
+                    }
+                }
+            }
+
+            if ($problems !== []) {
+                throw InvalidPluginGraphException::fromProblems($problems);
+            }
+        }
         $codec = new DefinitionsCodec;
         $components = [];
         foreach ($graph->schemaComponents as $class) {
diff --git a/packages/core/src/Plugins/Internal/CompiledPluginGraph.php b/packages/core/src/Plugins/Internal/CompiledPluginGraph.php
index 389243b0..c0d1c01b 100644
--- a/packages/core/src/Plugins/Internal/CompiledPluginGraph.php
+++ b/packages/core/src/Plugins/Internal/CompiledPluginGraph.php
@@ -4,6 +4,7 @@ declare(strict_types=1);
 
 namespace Chatom\Plugins\Internal;
 
+use Chatom\Agents\Data\AgentDefinition;
 use Chatom\Capabilities\Data\CapabilityDefinition;
 use Chatom\Channels\Data\ChannelTypeDefinition;
 use Chatom\Documents\NodeDefinition;
@@ -20,6 +21,7 @@ use Chatom\Spaces\ChatSpaceProvider;
 final readonly class CompiledPluginGraph
 {
     /**
+     * @param  array<string, AgentDefinition>  $agents  actor type => definition
      * @param  string  $key  fingerprint of the compiler inputs (registered classes, disabled ids)
      * @param  list<string>  $order  enabled plugin ids, dependencies first
      * @param  array<string, string>  $packages  enabled plugin id => Composer package
@@ -84,6 +86,7 @@ final readonly class CompiledPluginGraph
         public array $nodes = [],
         public array $nodeOwners = [],
         public array $schemaOwners = [],
+        public array $agents = [],
     ) {}
 
     /** @return list<string> capability ids contributed by the enabled plugins */
diff --git a/packages/core/src/Plugins/Internal/PluginGraphCompiler.php b/packages/core/src/Plugins/Internal/PluginGraphCompiler.php
index 87a889e5..17f659a6 100644
--- a/packages/core/src/Plugins/Internal/PluginGraphCompiler.php
+++ b/packages/core/src/Plugins/Internal/PluginGraphCompiler.php
@@ -4,6 +4,9 @@ declare(strict_types=1);
 
 namespace Chatom\Plugins\Internal;
 
+use Chatom\Agents\Contracts\AgentHandler;
+use Chatom\Agents\Contracts\TriggerPolicy;
+use Chatom\Agents\Data\AgentDefinition;
 use Chatom\Attributes\Spi;
 use Chatom\Capabilities\Contracts\CapabilityEvaluator;
 use Chatom\Capabilities\Data\CapabilityDefinition;
@@ -406,6 +409,36 @@ final class PluginGraphCompiler
             }
         }
 
+        $agents = [];
+        foreach ($declarations['agents'] ?? [] as $definition) {
+            if (! $definition instanceof AgentDefinition) {
+                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent";
+
+                continue;
+            }
+
+            if (isset($agents[$definition->actorType])) {
+                $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION agent {$definition->actorType} ({$id}, {$id})";
+            }
+            $agents[$definition->actorType] = true;
+
+            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $definition->actorType) !== 1 || $definition->maxDepth < 1 || $definition->maxDepth > 100) {
+                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent type or maxDepth";
+            }
+            foreach ($definition->allowedAgentOrigins as $origin) {
+                if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $origin) !== 1) {
+                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent origin allowlist";
+                }
+            }
+            $this->checkClass($id, $node, 'agent handler', $definition->handler, AgentHandler::class);
+            $this->checkClass($id, $node, 'agent trigger', $definition->trigger, TriggerPolicy::class);
+            foreach ([$definition->handler, $definition->trigger] as $class) {
+                if (! class_exists($class) || ! new ReflectionClass($class)->isInstantiable()) {
+                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent {$class} must be concrete";
+                }
+            }
+        }
+
         $slugs = [];
         foreach ($declarations['nodes'] ?? [] as $definition) {
             if (! $definition instanceof NodeDefinition) {
@@ -668,7 +701,7 @@ final class PluginGraphCompiler
         $unique = ['config' => 'config section', 'commands' => 'command'];
         $schema = self::CORE_SCHEMA_COMPONENTS;
         $stages = $stageOwners = $operations = $operationOwners = $channelTypes = $capabilities = [];
-        $nodes = $nodeOwners = $schemaOwners = [];
+        $nodes = $nodeOwners = $schemaOwners = $agents = [];
         foreach (self::coreNodes() as $core) {
             $owners['node'][$core->slug] = 'core';
             $nodes[$core->slug] = $core;
@@ -758,6 +791,12 @@ final class PluginGraphCompiler
                 }
             }
 
+            foreach ($declarations['agents'] ?? [] as $definition) {
+                if ($definition instanceof AgentDefinition && $claim('agent', $definition->actorType, $id)) {
+                    $agents[$definition->actorType] = $definition;
+                }
+            }
+
             foreach ($declarations['nodes'] ?? [] as $definition) {
                 if ($definition instanceof NodeDefinition && $claim('node', $definition->slug, $id)) {
                     $nodes[$definition->slug] = $definition;
@@ -813,6 +852,7 @@ final class PluginGraphCompiler
             nodes: $nodes,
             nodeOwners: $nodeOwners,
             schemaOwners: $schemaOwners,
+            agents: $agents,
         );
     }
 }
diff --git a/packages/core/src/Plugins/PluginRegistrar.php b/packages/core/src/Plugins/PluginRegistrar.php
index 907e6997..903e7f54 100644
--- a/packages/core/src/Plugins/PluginRegistrar.php
+++ b/packages/core/src/Plugins/PluginRegistrar.php
@@ -4,6 +4,7 @@ declare(strict_types=1);
 
 namespace Chatom\Plugins;
 
+use Chatom\Agents\Data\AgentDefinition;
 use Chatom\Attributes\Spi;
 use Chatom\Capabilities\Data\CapabilityDefinition;
 use Chatom\Channels\Data\ChannelTypeDefinition;
@@ -156,6 +157,11 @@ final class PluginRegistrar
     }
 
     /** A versioned document node: its codec, upgrade chain and interaction policy (PLUGIN_DUPLICATE_CONTRIBUTION on a taken slug). */
+    public function agent(AgentDefinition $agent): self
+    {
+        return $this->add('agents', $agent);
+    }
+
     public function node(NodeDefinition $node): self
     {
         return $this->add('nodes', $node);
diff --git a/packages/core/src/Telemetry/Enums/SignalName.php b/packages/core/src/Telemetry/Enums/SignalName.php
index 1ce6fb04..cc6040ec 100644
--- a/packages/core/src/Telemetry/Enums/SignalName.php
+++ b/packages/core/src/Telemetry/Enums/SignalName.php
@@ -21,6 +21,7 @@ enum SignalName: string
     case ProjDrift = 'SIG-PROJ-DRIFT';
     case RecoveryFail = 'SIG-RECOVERY-FAIL';
     case Corr = 'SIG-CORR';
+    case AgentsLoopStopped = 'agents.loop_stopped';
     case AfterCommitFail = 'SIG-AFTER-COMMIT-FAIL';
 
     public function unit(): string
@@ -44,7 +45,7 @@ enum SignalName: string
             self::Dlq => ['failure_class'],
             self::ProjDrift => ['projection'],
             self::RecoveryFail => ['outcome'],
-            self::Corr => [],
+            self::Corr, self::AgentsLoopStopped => [],
             self::AfterCommitFail => ['operation'],
         };
     }
diff --git a/tests/Integration/Pipelines/SendPipelineGraphTest.php b/tests/Integration/Pipelines/SendPipelineGraphTest.php
index 37e61dec..a3cab1be 100644
--- a/tests/Integration/Pipelines/SendPipelineGraphTest.php
+++ b/tests/Integration/Pipelines/SendPipelineGraphTest.php
@@ -21,6 +21,6 @@ it('prints the approved send graph with all companion contributions', function (
         'core.rate-limit', 'core.lock-channel', 'core.reauthorize-sender', 'core.persist-message',
         'core.persist-mentions', 'attachments.persist', 'core.attach-nodes', 'core.record-outbox',
         'broadcasting.publish-message-created', 'core.notify-offline', 'forum.mark-rerank',
-        'forum.project-search', 'core.dispatch-events',
+        'forum.project-search', 'core.dispatch-events', 'agents.trigger',
     ]);
 });
diff --git a/tests/Integration/Pipelines/all.txt b/tests/Integration/Pipelines/all.txt
index 75a96723..e48cfbc5 100644
--- a/tests/Integration/Pipelines/all.txt
+++ b/tests/Integration/Pipelines/all.txt
@@ -149,6 +149,7 @@ message.send  after_commit  core.notify-offline  Chatom\Messages\Internal\Pipeli
 message.send  after_commit  forum.mark-rerank  Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank  [channel_types=forum_topic]
 message.send  after_commit  forum.project-search  Chatom\Forum\Internal\Pipeline\ProjectSearchDocument  [channel_types=forum_topic]
 message.send  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
+message.send  after_commit  agents.trigger  Chatom\Agents\Internal\Pipeline\TriggerAgents
 node.act  authorize  core.authorize-interaction  Chatom\Documents\Internal\Pipeline\AuthorizeInteraction
 node.act  validate  core.resolve-node  Chatom\Documents\Internal\Pipeline\ResolveNode
 node.act  lock  core.lock-channel  Chatom\Documents\Internal\Pipeline\LockMessageChannel
diff --git a/tests/Integration/Pipelines/message.send.txt b/tests/Integration/Pipelines/message.send.txt
index c8020b43..5a8dcac7 100644
--- a/tests/Integration/Pipelines/message.send.txt
+++ b/tests/Integration/Pipelines/message.send.txt
@@ -19,3 +19,4 @@ message.send  after_commit  core.notify-offline  Chatom\Messages\Internal\Pipeli
 message.send  after_commit  forum.mark-rerank  Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank  [channel_types=forum_topic]
 message.send  after_commit  forum.project-search  Chatom\Forum\Internal\Pipeline\ProjectSearchDocument  [channel_types=forum_topic]
 message.send  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
+message.send  after_commit  agents.trigger  Chatom\Agents\Internal\Pipeline\TriggerAgents

### FINAL SOURCE composer.json
1: {
2:     "name": "axiomasoft/chatom-monorepo",
3:     "description": "Development monorepo for chatom \u2014 embeddable, transport-agnostic Laravel chat domain core (spaces, channels, members, messages).",
4:     "license": "MIT",
5:     "type": "project",
6:     "authors": [
7:         {
8:             "name": "Dmitry Vostrikov",
9:             "email": "dv.vostrikov@gmail.com"
10:         }
11:     ],
12:     "require": {
13:         "php": "^8.4",
14:         "axiomasoft/chatom": "1.0.0-rc.1",
15:         "axiomasoft/chatom-full": "1.0.0-rc.1",
16:         "axiomasoft/chatom-attachments": "1.0.0-rc.1",
17:         "axiomasoft/chatom-presence": "1.0.0-rc.1",
18:         "axiomasoft/chatom-search": "1.0.0-rc.1",
19:         "axiomasoft/chatom-poll": "1.0.0-rc.1",
20:         "axiomasoft/chatom-forum": "1.0.0-rc.1",
21:         "axiomasoft/chatom-voice-message": "1.0.0-rc.1",
22:         "axiomasoft/chatom-webhooks": "1.0.0-rc.1",
23:         "axiomasoft/chatom-broadcasting": "1.0.0-rc.1"
24:     },
25:     "require-dev": {
26:         "laravel/pint": "^1.18",
27:         "rector/rector": "^2.0",
28:         "pestphp/pest": "^5.0",
29:         "orchestra/testbench": "^10.12|^11.3",
30:         "phpstan/phpstan": "^2.2.14",
31:         "larastan/larastan": "^3.12",
32:         "opis/json-schema": "2.3.0",
33:         "pestphp/pest-plugin-type-coverage": "^5.0",
34:         "nette/neon": "^3.4",
35:         "axiomasoft/chatom-testkit": "1.0.0-rc.1",
36:         "nikic/php-parser": "^5.4",
37:         "phpstan/phpdoc-parser": "^2.3"
38:     },
39:     "autoload-dev": {
40:         "psr-4": {
41:             "Chatom\\Tests\\": "tests/",
42:             "Acme\\EchoBot\\": "examples/echo-bot/src/",
43:             "Acme\\EchoBot\\Tests\\": "examples/echo-bot/tests/"
44:         }
45:     },
46:     "repositories": [
47:         {
48:             "type": "path",
49:             "url": "examples/*",
50:             "options": {
51:                 "versions": {
52:                     "acme/chatom-badge": "1.0.0-rc.1",
53:                     "acme/chatom-echo-bot": "1.0.0-rc.1"
54:                 }
55:             }
56:         },
57:         {
58:             "type": "path",
59:             "url": "packages/*",
60:             "options": {
61:                 "versions": {
62:                     "axiomasoft/chatom": "1.0.0-rc.1",
63:                     "axiomasoft/chatom-full": "1.0.0-rc.1",
64:                     "axiomasoft/chatom-attachments": "1.0.0-rc.1",
65:                     "axiomasoft/chatom-presence": "1.0.0-rc.1",
66:                     "axiomasoft/chatom-search": "1.0.0-rc.1",
67:                     "axiomasoft/chatom-forum": "1.0.0-rc.1",
68:                     "axiomasoft/chatom-poll": "1.0.0-rc.1",
69:                     "axiomasoft/chatom-voice-message": "1.0.0-rc.1",
70:                     "axiomasoft/chatom-webhooks": "1.0.0-rc.1",
71:                     "axiomasoft/chatom-broadcasting": "1.0.0-rc.1",
72:                     "axiomasoft/chatom-testkit": "1.0.0-rc.1"
73:                 }
74:             }
75:         }
76:     ],
77:     "minimum-stability": "dev",
78:     "prefer-stable": true,
79:     "config": {
80:         "allow-plugins": {
81:             "pestphp/pest-plugin": true
82:         }
83:     },
84:     "scripts": {
85:         "test": "@php -d memory_limit=1G vendor/bin/pest",
86:         "test:unit": "CHATOM_TEST_SUITE=Unit bash scripts/test-packages.sh",
87:         "test:feature": "CHATOM_TEST_SUITE=Feature bash scripts/test-packages.sh",
88:         "test:arch": "vendor/bin/pest --testsuite=Arch",
89:         "test:docs-claims": "php scripts/docs-claim-gate.php",
90:         "generate:api-reference": "php scripts/generate-api-reference.php",
91:         "test:laravel-consumer": "bash scripts/test-laravel-reference-consumer.sh",
92:         "test:typescript-consumer": "bash scripts/test-typescript-reference-consumer.sh",
93:         "test:performance": "@php -d memory_limit=1G vendor/bin/pest --testsuite=Performance",
94:         "test:contract-fixtures": "vendor/bin/pest tests/Integration/ContractFixtureParityTest.php",
95:         "test:regression-baseline": "bash scripts/test-regression-baseline.sh",
96:         "test:types": "vendor/bin/pest --type-coverage --min=98",
97:         "lint": "vendor/bin/pint",
98:         "lint:check": "vendor/bin/pint --test",
99:         "analyse": "vendor/bin/phpstan analyse --memory-limit=1G",
100:         "refactor": "vendor/bin/rector process",
101:         "refactor:check": "vendor/bin/rector process --dry-run",
102:         "check": [
103:             "@lint:check",
104:             "@analyse",
105:             "@refactor:check",
106:             "@php scripts/generate-api-reference.php --check",
107:             "@php scripts/generate-schema-migrations.php --check",
108:             "@php scripts/generate-node-manifest.php --check",
109:             "@test:config-schema",
110:             "@test:pipelines-doc",
111:             "@test:data-model-doc",
112:             "@test"
113:         ],
114:         "fix": [
115:             "@lint",
116:             "@refactor"
117:         ],
118:         "analyse:baseline-guard": "@php scripts/phpstan-baseline-guard.php",
119:         "test:packages": "bash scripts/test-packages.sh",
120:         "test:ownership": "vendor/bin/pest tests/Arch/OwnershipGateTest.php",
121:         "test:support-matrix": "@php scripts/support-matrix-gate.php",
122:         "test:golden": "@php -d memory_limit=1G vendor/bin/pest --testsuite=Golden",
123:         "golden:update": "CHATOM_GOLDEN_UPDATE=1 php -d memory_limit=1G vendor/bin/pest --testsuite=Golden",
124:         "check:affected": "bash scripts/check-affected.sh",
125:         "test:api-manifest": "vendor/bin/pest tests/Arch/ApiManifestTest.php",
126:         "generate:api-manifest": "php scripts/generate-api-manifest.php",
127:         "test:api-classification": "vendor/bin/pest tests/Arch/ApiClassificationTest.php",
128:         "test:config-schema": "@php scripts/generate-config-schema.php --check",
129:         "test:pipelines-doc": "@php scripts/generate-pipelines-doc.php --check",
130:         "test:data-model-doc": "@php scripts/generate-data-model-doc.php --check",
131:         "generate:node-manifest": "php scripts/generate-node-manifest.php"
132:     },
133:     "scripts-descriptions": {
134:         "check": "Run every CI gate locally: code style, static analysis, refactor dry-run and tests.",
135:         "fix": "Auto-fix code style (Pint) and apply Rector refactorings."
136:     },
137:     "extra": {
138:         "chatom": {
139:             "unowned_allowed": {
140:                 "npm": [
141:                     "playground"
142:                 ]
143:             },
144:             "release-version": "1.0.0-rc.1"
145:         }
146:     }
147: }

### FINAL SOURCE docs/.vitepress/config.ts
1: import { defineConfig, type DefaultTheme } from 'vitepress'
2: 
3: const GITHUB = 'https://github.com/axiomasoft/chatom'
4: 
5: const nav: DefaultTheme.NavItem[] = [
6:   { text: 'Guide', link: '/guide/introduction', activeMatch: '/guide/' },
7:   { text: 'Concepts', link: '/concepts/channels-and-messages', activeMatch: '/concepts/' },
8:   { text: 'Features', link: '/features/reactions-pins-mentions', activeMatch: '/features/' },
9:   { text: 'Architecture', link: '/architecture/philosophy', activeMatch: '/architecture/' },
10:   { text: 'Reference', link: '/reference/rest-api', activeMatch: '/reference/' },
11: ]
12: 
13: const sidebar: DefaultTheme.SidebarItem[] = [
14:   {
15:     text: 'Guide',
16:     collapsed: false,
17:     items: [
18:       { text: 'Introduction', link: '/guide/introduction' },
19:       { text: 'Installation', link: '/guide/installation' },
20:       { text: 'Glossary', link: '/guide/glossary' },
21:       { text: 'Configuration', link: '/guide/configuration' },
22:       { text: 'Quick start', link: '/guide/quick-start' },
23:       { text: 'Diagnosis', link: '/guide/diagnosis' },
24:       { text: 'Recovery', link: '/guide/recovery' },
25:       { text: 'Retry and reconnect', link: '/guide/retry-and-reconnect' },
26:       { text: 'Privacy', link: '/guide/privacy' },
27:     ],
28:   },
29:   {
30:     text: 'Concepts',
31:     collapsed: false,
32:     items: [
33:       { text: 'Channels & messages', link: '/concepts/channels-and-messages' },
34:       { text: 'Members, roles & grants', link: '/concepts/members-and-grants' },
35:       { text: 'Spaces (embeddable modules)', link: '/concepts/spaces' },
36:     ],
37:   },
38:   {
39:     text: 'Features',
40:     collapsed: false,
41:     items: [
42:       { text: 'Reactions, pins & mentions', link: '/features/reactions-pins-mentions' },
43:       { text: 'Attachments & search', link: '/features/attachments-and-search' },
44:       { text: 'Read receipts, typing & presence', link: '/features/presence' },
45:       { text: 'Voice messages', link: '/features/voice-message' },
46:       { text: 'Per-viewer projection', link: '/features/per-viewer-projection' },
47:       { text: 'Polls', link: '/features/poll' },
48:       { text: 'Forum (Q&A)', link: '/features/forum' },
49:     ],
50:   },
51:   {
52:     text: 'Realtime',
53:     collapsed: false,
54:     items: [
55:       { text: 'Realtime broadcasting', link: '/realtime/broadcasting' },
56:       { text: 'Webhooks & the outbox (historical)', link: '/realtime/webhooks' },
57:     ],
58:   },
59:   {
60:     text: 'Architecture',
61:     collapsed: false,
62:     items: [
63:       { text: 'Design philosophy', link: '/architecture/philosophy' },
64:       { text: 'Package topology', link: '/architecture/structure' },
65:       { text: 'Core boundary & temporary seams', link: '/architecture/core-boundary' },
66:       { text: 'Layer dependency rules', link: '/architecture/layering-rules' },
67:     ],
68:   },
69:   {
70:     text: 'Reference',
71:     collapsed: false,
72:     items: [
73:       { text: 'Drivers reference', link: '/reference/drivers' },
74:       { text: 'REST API reference', link: '/reference/rest-api' },
75:       { text: 'Events & console commands', link: '/reference/events-and-commands' },
76:       { text: 'Schema commands', link: '/reference/commands' },
77:       { text: 'Data model reference', link: '/reference/data-model' },
78:       { text: 'Config schema', link: '/reference/config-schema' },
79:       { text: 'Public surface', link: '/reference/public-surface' },
80:       { text: 'API snapshot', link: '/reference/api-snapshot' },
81:       { text: 'Events wire contract', link: '/reference/events-wire' },
82:       { text: 'REST wire contract', link: '/reference/rest-wire' },
83:       { text: 'Extension points', link: '/reference/extension-points' },
84:       { text: 'Scale contract', link: '/reference/scale-contract' },
85:       { text: 'SemVer policy', link: '/reference/semver-policy' },
86:       { text: 'Release truth', link: '/reference/release-truth' },
87:       { text: 'PHP public exports', link: '/reference/php-exports' },
88:       { text: 'TypeScript public exports', link: '/reference/ts-exports' },
89:       { text: 'ADR-0001: Package structure canon', link: '/reference/adr/0001-package-structure-canon' },
90:       { text: 'ADR-0002: Partitioning & upgrade path', link: '/reference/adr/0002-partitioning-and-upgrade-path' },
91:     ],
92:   },
93:   {
94:     text: 'Upgrade',
95:     collapsed: false,
96:     items: [
97:       { text: 'P09 naming', link: '/upgrade/p09-naming' },
98:       { text: 'P08 forum connection', link: '/upgrade/p08-forum-connection' },
99:       { text: 'P08 attachment staging', link: '/upgrade/p08-attachment-staging' },
100:     ],
101:   },
102:   {
103:     text: 'Advanced',
104:     collapsed: false,
105:     items: [
106:       { text: 'Extending chatom', link: '/advanced/extending' },
107:       { text: 'Writing a plugin', link: '/advanced/plugins' },
108:       { text: 'Building a bot', link: '/advanced/agents' },
109:       { text: 'Schema lifecycle', link: '/advanced/schema' },
110:     ],
111:   },
112: ]
113: 
114: export default defineConfig({
115:   title: 'chatom',
116:   description: 'Embeddable, transport-agnostic Laravel chat domain core.',
117:   cleanUrls: true,
118:   lastUpdated: true,
119:   lang: 'en-US',
120: 
121:   head: [
122:     ['link', { rel: 'icon', href: '/favicon.ico' }],
123:   ],
124: 
125:   themeConfig: {
126:     nav,
127:     sidebar,
128:     socialLinks: [
129:       { icon: 'github', link: GITHUB },
130:     ],
131:     search: {
132:       provider: 'local',
133:     },
134:     outline: { label: 'On this page', level: [2, 3] },
135:     docFooter: { prev: 'Previous', next: 'Next' },
136:     editLink: {
137:       pattern: `${GITHUB}/edit/main/docs/:path`,
138:       text: 'Edit this page on GitHub',
139:     },
140:     lastUpdated: { text: 'Last updated' },
141:   },
142: })

### FINAL SOURCE packages/core/src/Agents/Contracts/Agent.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Contracts;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Attributes\Spi;
9: 
10: /**
11:  * Marks an actor as an agent. The handler key selects the AgentHandler;
12:  * the agent's behavior lives outside the core.
13:  */
14: #[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
15: interface Agent extends Actor
16: {
17:     public function handlerKey(): string;
18: }

### FINAL SOURCE packages/core/src/Agents/Contracts/AgentHandler.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Contracts;
6: 
7: use Chatom\Attributes\Spi;
8: 
9: /**
10:  * Produces an agent's reply to an incoming message. Implementations live
11:  * outside the core. A silent handler returns without calling the reply port.
12:  */
13: #[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
14: interface AgentHandler
15: {
16:     public function key(): string;
17: 
18:     public function handle(AgentTrigger $trigger, AgentReply $reply): void;
19: }

### FINAL SOURCE packages/core/src/Agents/Contracts/AgentReply.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Contracts;
6: 
7: use Chatom\Attributes\Spi;
8: use Chatom\Messages\Data\MessageId;
9: 
10: #[Spi(kind: Spi::CALL, since: '1.0')]
11: interface AgentReply
12: {
13:     public function send(string $body): MessageId;
14: 
15:     public function draft(string $body): MessageId;
16: 
17:     public function revise(MessageId $message, string $body): void;
18: 
19:     /** Alias of revise for existing handlers. */
20:     public function edit(MessageId $message, string $body): void;
21: }

### FINAL SOURCE packages/core/src/Agents/Contracts/AgentTrigger.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Contracts;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Attributes\Spi;
9: use Chatom\Channels\Data\ChannelId;
10: use Chatom\Messages\Data\MessageView;
11: use Chatom\Spaces\Data\SpaceId;
12: 
13: #[Spi(kind: Spi::CALL, since: '1.0')]
14: final readonly class AgentTrigger
15: {
16:     public function __construct(
17:         public SpaceId $space,
18:         public ChannelId $channel,
19:         public MessageView $message,
20:         public ActorRef $agent,
21:         public string $channelType = 'messaging',
22:         public int $depth = 0,
23:     ) {}
24: }

### FINAL SOURCE packages/core/src/Agents/Contracts/TriggerPolicy.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Contracts;
6: 
7: use Chatom\Attributes\Spi;
8: 
9: #[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
10: interface TriggerPolicy
11: {
12:     public function shouldTrigger(AgentTrigger $trigger): bool;
13: }

### FINAL SOURCE packages/core/src/Agents/Data/AgentDefinition.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Data;
6: 
7: use Chatom\Agents\Contracts\AgentHandler;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Attributes\Spi;
10: 
11: #[Spi(kind: Spi::CALL, since: '1.0')]
12: final readonly class AgentDefinition
13: {
14:     /**
15:      * @param  class-string<AgentHandler>  $handler
16:      * @param  class-string<TriggerPolicy>  $trigger
17:      * @param  list<string>  $allowedAgentOrigins  actor types whose agent messages may trigger this definition
18:      */
19:     public function __construct(
20:         public string $actorType,
21:         public string $handler,
22:         public string $trigger,
23:         public int $maxDepth = 3,
24:         public array $allowedAgentOrigins = [],
25:     ) {}
26: }

### FINAL SOURCE packages/core/src/Agents/Internal/Data/AgentDepth.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Internal\Data;
6: 
7: final readonly class AgentDepth
8: {
9:     public function __construct(public int $value) {}
10: }

### FINAL SOURCE packages/core/src/Agents/Internal/Jobs/RunAgentHandler.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Internal\Jobs;
6: 
7: use Chatom\Actors\Contracts\ActorDirectory;
8: use Chatom\Actors\Enums\ActorKind;
9: use Chatom\Agents\Contracts\Agent;
10: use Chatom\Agents\Contracts\AgentTrigger;
11: use Chatom\Agents\Internal\Services\MessageAgentReply;
12: use Chatom\Messages\Contracts\Messages;
13: use Chatom\Plugins\Internal\PluginContributions;
14: use Chatom\Telemetry\Contracts\SignalRecorder;
15: use Chatom\Telemetry\Enums\SignalName;
16: use Illuminate\Bus\Queueable;
17: use Illuminate\Contracts\Container\Container;
18: use Illuminate\Contracts\Queue\ShouldBeUnique;
19: use Illuminate\Contracts\Queue\ShouldQueue;
20: use Illuminate\Foundation\Bus\Dispatchable;
21: 
22: final class RunAgentHandler implements ShouldBeUnique, ShouldQueue
23: {
24:     use Dispatchable;
25:     use Queueable;
26: 
27:     public int $uniqueFor = 3600;
28: 
29:     public function __construct(public readonly AgentTrigger $trigger)
30:     {
31:         $this->afterCommit();
32:     }
33: 
34:     public function uniqueId(): string
35:     {
36:         return hash('sha256', json_encode([$this->trigger->space->value, (string) $this->trigger->agent, $this->trigger->message->id->value], JSON_THROW_ON_ERROR));
37:     }
38: 
39:     public function handle(Container $container, PluginContributions $plugins, ActorDirectory $actors, Messages $messages, SignalRecorder $signals): void
40:     {
41:         $definition = $plugins->graph()->agents[$this->trigger->agent->type] ?? null;
42: 
43:         if ($definition === null || $actors->kindOf($this->trigger->agent) !== ActorKind::Agent) {
44:             return;
45:         }
46: 
47:         if ($this->trigger->depth + 1 > $definition->maxDepth) {
48:             $signals->count(SignalName::AgentsLoopStopped, 1);
49: 
50:             return;
51:         }
52:         $actor = $actors->resolve($this->trigger->agent);
53:         $handler = $container->make($definition->handler);
54: 
55:         if (! $actor instanceof Agent || $actor->handlerKey() !== $handler->key()) {
56:             return;
57:         }
58:         $handler->handle($this->trigger, new MessageAgentReply($messages, $this->trigger));
59:     }
60: }

### FINAL SOURCE packages/core/src/Agents/Internal/Pipeline/TriggerAgents.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Internal\Pipeline;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Actors\Enums\ActorKind;
9: use Chatom\Agents\Contracts\AgentTrigger;
10: use Chatom\Agents\Internal\Data\AgentDepth;
11: use Chatom\Agents\Internal\Jobs\RunAgentHandler;
12: use Chatom\Channels\Internal\Contracts\ChannelRepository;
13: use Chatom\Messages\Internal\Views\MessageViewMapper;
14: use Chatom\Messages\Pipeline\SentMessage;
15: use Chatom\Operations\Pipeline\OperationContext;
16: use Chatom\Operations\Pipeline\Stage;
17: use Chatom\Plugins\Internal\PluginContributions;
18: use Chatom\Spaces\Contracts\SpaceDefinitions;
19: use Chatom\Telemetry\Contracts\SignalRecorder;
20: use Chatom\Telemetry\Enums\SignalName;
21: use Illuminate\Contracts\Container\Container;
22: 
23: final readonly class TriggerAgents implements Stage
24: {
25:     public function __construct(
26:         private PluginContributions $plugins,
27:         private ChannelRepository $channels,
28:         private SpaceDefinitions $spaces,
29:         private MessageViewMapper $views,
30:         private Container $container,
31:         private SignalRecorder $signals,
32:     ) {}
33: 
34:     public function handle(OperationContext $context): void
35:     {
36:         $definitions = $this->plugins->graph()->agents;
37: 
38:         if ($definitions === []) {
39:             return;
40:         }
41:         $space = $this->spaces->get($context->space());
42:         $message = $this->views->map($context->get(SentMessage::class)->message, $space);
43:         $depth = $context->origin() === ActorKind::Agent ? ($message->extraData['chatom.agent.depth'] ?? 0) : 0;
44:         $depth = is_int($depth) && $depth >= 0 ? $depth : 0;
45:         $context->put(new AgentDepth($depth));
46:         $cursor = null;
47:         do {
48:             $members = $this->channels->paginateMembers($message->channel->value, $cursor, 100, $space->getId());
49:             foreach ($members->items() as $member) {
50:                 $agent = ActorRef::of((string) $member->getAttribute('user_type'), (string) $member->getAttribute('user_id'));
51:                 $definition = $definitions[$agent->type] ?? null;
52: 
53:                 if ($definition === null || ($context->origin() === ActorKind::Agent && ! in_array($message->sender->type, $definition->allowedAgentOrigins, true))) {
54:                     continue;
55:                 }
56: 
57:                 if ($depth + 1 > $definition->maxDepth) {
58:                     $this->signals->count(SignalName::AgentsLoopStopped, 1);
59: 
60:                     continue;
61:                 }
62:                 $trigger = new AgentTrigger($context->space(), $message->channel, $message, $agent, $context->channelType() ?? 'messaging', $depth);
63:                 $policy = $this->container->make($definition->trigger);
64: 
65:                 if ($policy->shouldTrigger($trigger)) {
66:                     RunAgentHandler::dispatch($trigger);
67:                 }
68:             }
69:             $cursor = $members->nextCursor()?->encode();
70:         } while ($cursor !== null);
71:     }
72: }

### FINAL SOURCE packages/core/src/Agents/Internal/Services/MessageAgentReply.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Internal\Services;
6: 
7: use Chatom\Agents\Contracts\AgentReply;
8: use Chatom\Agents\Contracts\AgentTrigger;
9: use Chatom\Documents\Data\MessageDocument;
10: use Chatom\Messages\Contracts\Messages;
11: use Chatom\Messages\Data\EditMessage;
12: use Chatom\Messages\Data\FindMessage;
13: use Chatom\Messages\Data\MessageId;
14: use Chatom\Messages\Data\SendMessage;
15: use LogicException;
16: 
17: final class MessageAgentReply implements AgentReply
18: {
19:     private int $sequence = 0;
20: 
21:     /** @var array<string, true> */
22:     private array $messages = [];
23: 
24:     public function __construct(private readonly Messages $api, private readonly AgentTrigger $trigger) {}
25: 
26:     public function send(string $body): MessageId
27:     {
28:         $key = 'agent:'.$this->trigger->agent->type.':'.$this->trigger->agent->id.':'.$this->trigger->message->id->value;
29:         $number = $this->sequence++;
30: 
31:         if ($number > 0) {
32:             $key .= ':'.$number;
33:         }
34: 
35:         // Combined actor and message identities can exceed the 128-byte key budget.
36:         if (strlen($key) > 128) {
37:             $key = 'agent:'.hash('sha256', $key);
38:         }
39:         $result = $this->api->send(new SendMessage(
40:             channel: $this->trigger->channel,
41:             sender: $this->trigger->agent,
42:             content: MessageDocument::fromPlainText($body),
43:             space: $this->trigger->space,
44:             clientMessageId: $key,
45:             extraData: ['chatom.agent.depth' => $this->trigger->depth + 1],
46:         ));
47:         $this->messages[$result->message->id->value] = true;
48: 
49:         return $result->message->id;
50:     }
51: 
52:     public function draft(string $body): MessageId
53:     {
54:         return $this->send($body);
55:     }
56: 
57:     public function revise(MessageId $message, string $body): void
58:     {
59:         if (! isset($this->messages[$message->value])) {
60:             throw new LogicException('An agent reply may revise only messages produced by this reply.');
61:         }
62:         $current = $this->api->find(new FindMessage($message, $this->trigger->space));
63:         $content = MessageDocument::fromPlainText($body);
64: 
65:         if ($current->content->toArray() === $content->toArray()) {
66:             return;
67:         }
68:         $this->api->edit(new EditMessage(
69:             message: $message,
70:             actor: $this->trigger->agent,
71:             content: $content,
72:             space: $this->trigger->space,
73:             expectedRevision: $current->revision,
74:         ));
75:     }
76: 
77:     public function edit(MessageId $message, string $body): void
78:     {
79:         $this->revise($message, $body);
80:     }
81: }

### FINAL SOURCE packages/core/src/Agents/Triggers/ChannelTypeTrigger.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Triggers;
6: 
7: use Chatom\Agents\Contracts\AgentTrigger;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Attributes\Spi;
10: 
11: /** Bind this policy with the channel type your application selects. */
12: #[Spi(kind: Spi::CALL, since: '1.0')]
13: final readonly class ChannelTypeTrigger implements TriggerPolicy
14: {
15:     public function __construct(private string $channelType) {}
16: 
17:     public function shouldTrigger(AgentTrigger $trigger): bool
18:     {
19:         return $trigger->channelType === $this->channelType;
20:     }
21: }

### FINAL SOURCE packages/core/src/Agents/Triggers/CommandTrigger.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Triggers;
6: 
7: use Chatom\Agents\Contracts\AgentTrigger;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Attributes\Spi;
10: 
11: /** Bind this policy with a command including its prefix, e.g. /echo. */
12: #[Spi(kind: Spi::CALL, since: '1.0')]
13: final readonly class CommandTrigger implements TriggerPolicy
14: {
15:     public function __construct(private string $command) {}
16: 
17:     public function shouldTrigger(AgentTrigger $trigger): bool
18:     {
19:         return $this->command !== '' && preg_match('/^'.preg_quote($this->command, '/').'(?:\\s|$)/u', $trigger->message->body) === 1;
20:     }
21: }

### FINAL SOURCE packages/core/src/Agents/Triggers/DirectChannelTrigger.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Triggers;
6: 
7: use Chatom\Agents\Contracts\AgentTrigger;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Attributes\Spi;
10: 
11: #[Spi(kind: Spi::CALL, since: '1.0')]
12: final readonly class DirectChannelTrigger implements TriggerPolicy
13: {
14:     public function shouldTrigger(AgentTrigger $trigger): bool
15:     {
16:         return $trigger->channelType === 'direct';
17:     }
18: }

### FINAL SOURCE packages/core/src/Agents/Triggers/MentionTrigger.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Agents\Triggers;
6: 
7: use Chatom\Agents\Contracts\AgentTrigger;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Attributes\Spi;
10: 
11: /** Typed text mentions use @type:id; legacy document userId mentions target users only. */
12: #[Spi(kind: Spi::CALL, since: '1.0')]
13: final readonly class MentionTrigger implements TriggerPolicy
14: {
15:     public function shouldTrigger(AgentTrigger $trigger): bool
16:     {
17:         $target = preg_quote((string) $trigger->agent, '/');
18: 
19:         return preg_match('/(?<![\\w@])@'.$target.'(?![\\w.:-])/u', $trigger->message->body) === 1;
20:     }
21: }

### FINAL SOURCE packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Configuration\Internal\Services;
6: 
7: use Chatom\Agents\Internal\Pipeline\TriggerAgents;
8: use Chatom\Capabilities\Enums\Capability;
9: use Chatom\Capabilities\Internal\CapabilityRegistry;
10: use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
11: use Chatom\Channels\ChannelTypeRegistry;
12: use Chatom\Configuration\Data\CompileContext;
13: use Chatom\Configuration\Data\DriverSettings;
14: use Chatom\Configuration\Data\IdStrategySettings;
15: use Chatom\Configuration\Data\StorageSettings;
16: use Chatom\Configuration\Exceptions\InvalidConfigurationException;
17: use Chatom\Configuration\Internal\Settings\ActorSettings;
18: use Chatom\Configuration\Internal\Settings\SpaceProviders;
19: use Chatom\Documents\Internal\NodeRegistry;
20: use Chatom\Operations\Internal\Pipeline\CoreOperations;
21: use Chatom\Operations\Internal\Pipeline\OperationChain;
22: use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
23: use Chatom\Operations\Internal\Services\FingerprintVersions;
24: use Chatom\Operations\Pipeline\Effects;
25: use Chatom\Operations\Pipeline\Phase;
26: use Chatom\Operations\Pipeline\StageDefinition;
27: use Chatom\Plugins\Internal\CompiledPluginGraph;
28: use Chatom\Plugins\Internal\PluginGraphCompiler;
29: use Chatom\Schema\Contracts\SchemaComponent;
30: use Chatom\Schema\Exceptions\InvalidSchemaException;
31: use Chatom\Schema\Internal\Data\CompiledSchema;
32: use Chatom\Schema\Internal\Services\SchemaCompiler;
33: use Chatom\Schema\Internal\Services\SchemaSpaces;
34: use Chatom\Spaces\ChatSpaceProvider;
35: use Chatom\Spaces\Exceptions\SharedStorageException;
36: use Chatom\Spaces\Internal\SpaceRegistry;
37: use Chatom\Spaces\Space;
38: 
39: /**
40:  * Pure config → RuntimeDefinitions compiler (D05/D06). No database, no network,
41:  * no closures: the input is the `chatom` config array (config-cache safe) plus
42:  * provider FQCNs already listed there.
43:  */
44: final class ConfigurationCompiler
45: {
46:     /** Core fallback of each driver type (DriversSection defaults): a plugin default driver replaces only these. */
47:     public const array DRIVER_FALLBACKS = ['broadcast' => 'null', 'storage' => 'null', 'push' => 'null', 'search' => 'null', 'presence' => 'array'];
48: 
49:     /**
50:      * Build stage 2 registries from compiled sections, without opening a database.
51:      *
52:      * @param  list<SchemaComponent>  $components
53:      */
54:     public static function build(CompiledSections $sections, CompileContext $context, array $components = [], CompiledPluginGraph $plugins = new CompiledPluginGraph): RuntimeDefinitions
55:     {
56:         FingerprintVersions::assertSupported(FingerprintVersions::CURRENT);
57:         $sections = self::withPluginContributions($sections, $plugins);
58:         $storage = $sections->get(StorageSettings::class);
59:         $ids = $sections->get(IdStrategySettings::class);
60:         $providers = $sections->get(SpaceProviders::class);
61:         $channelTypes = $sections->get(ChannelTypeRegistry::class);
62:         $nodes = NodeRegistry::fromGraph($plugins);
63:         $spaces = self::compileSpaces(
64:             providers: $providers,
65:             storage: $storage,
66:             ids: $ids,
67:             channelTypes: $channelTypes,
68:             context: $context,
69:             sections: $sections,
70:             schemaActive: $components !== [],
71:             plugins: $plugins,
72:         );
73:         PluginGraphCompiler::assertDatabases($plugins, self::spaceDrivers($spaces, $context));
74:         $capabilities = CapabilityCompiler::compile(
75:             spaces: $spaces,
76:             nodes: $nodes,
77:             config: ['models' => $storage->models, 'table_names' => $storage->tables],
78:             definitions: $plugins->capabilities,
79:         );
80:         $contributed = [
81:             StageDefinition::make('agents.trigger')->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')->effects(Effects::External)->handledBy(TriggerAgents::class),
82:             ...$context->stages,
83:         ];
84:         foreach ($spaces->all() as $space) {
85:             array_push($contributed, ...$space->stages());
86:         }
87:         $operations = CoreOperations::definitions();
88:         foreach ($plugins->operations as $operation) {
89:             $operations[] = OperationChain::forPlugin($operation->id, $plugins->operationOwners[$operation->id], $operation->receipts);
90:         }
91:         $pipelines = (new PipelineCompiler)->compile(
92:             operations: $operations,
93:             contributed: $contributed,
94:             capabilities: array_values(array_unique([
95:                 ...array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
96:                 ...$plugins->capabilityIds(),
97:             ])),
98:             unsafeReplacements: $context->unsafePipelineReplacements,
99:             stageOwners: $plugins->stageOwners,
100:         );
101: 
102:         // An empty registry keeps the legacy storage checks and table maps; the schema compiles only with components.
103:         if ($components === []) {
104:             $compiledSchema = new CompiledSchema(components: [], spaces: [], applicable: []);
105:         } else {
106:             [$schemaSpaces, $problems] = SchemaSpaces::from($spaces->all(), $context->connectionPrefixes);
107: 
108:             if ($problems !== []) {
109:                 throw InvalidSchemaException::fromProblems($problems);
110:             }
111:             $compiledSchema = (new SchemaCompiler)->compile($components, $schemaSpaces, $context->connectionIdentities);
112:         }
113:         $digest = self::digest([
114:             'settings' => (new DefinitionsCodec)->encode($sections->settings),
115:             'spaces' => self::spaceDigest($spaces->all()),
116:             'capabilities' => self::capabilityDigest($capabilities),
117:             'pipelines' => (new DefinitionsCodec)->encode($pipelines),
118:             'compiled_schema' => (new DefinitionsCodec)->encode($compiledSchema),
119:             'plugins' => (new DefinitionsCodec)->encode($plugins),
120:         ]);
121: 
122:         return new RuntimeDefinitions(
123:             settings: $sections->settings,
124:             spaces: $spaces,
125:             capabilities: $capabilities,
126:             digest: $digest,
127:             schema: $sections->schema,
128:             unsafePaths: $sections->unsafePaths,
129:             pipelines: $pipelines,
130:             compiledSchema: $compiledSchema,
131:             plugins: $plugins,
132:         );
133:     }
134: 
135:     /**
136:      * Plugin contributions to sections a host also configures; the explicit host setting always wins: plugin space
137:      * providers, channel types (after presets and config), default space-entity models and default drivers (only
138:      * while the host keeps the core fallback). Idempotent: the loader applies it before building schema components.
139:      */
140:     public static function withPluginContributions(CompiledSections $sections, CompiledPluginGraph $plugins): CompiledSections
141:     {
142:         $settings = $sections->settings;
143:         $providers = $settings[SpaceProviders::class] ?? null;
144:         $channelTypes = $settings[ChannelTypeRegistry::class] ?? null;
145:         $storage = $settings[StorageSettings::class] ?? null;
146:         $drivers = $settings[DriverSettings::class] ?? null;
147: 
148:         if ($plugins->spaces !== [] && $providers instanceof SpaceProviders) {
149:             $settings[SpaceProviders::class] = new SpaceProviders($providers->default, array_values(array_unique([...$providers->providers, ...$plugins->spaces])));
150:         }
151: 
152:         if ($plugins->channelTypes !== [] && $channelTypes instanceof ChannelTypeRegistry) {
153:             $settings[ChannelTypeRegistry::class] = new ChannelTypeRegistry($channelTypes->all() + $plugins->channelTypes);
154:         }
155: 
156:         if ($plugins->models !== [] && $storage instanceof StorageSettings) {
157:             $settings[StorageSettings::class] = new StorageSettings($storage->tables, $storage->models + $plugins->models);
158:         }
159: 
160:         if ($plugins->driverDefaults !== [] && $drivers instanceof DriverSettings) {
161:             $names = [];
162:             foreach (self::DRIVER_FALLBACKS as $type => $fallback) {
163:                 $current = $drivers->for($type);
164:                 $names[$type] = $current === $fallback && isset($plugins->driverDefaults[$type]) ? $plugins->driverDefaults[$type] : $current;
165:             }
166:             $settings[DriverSettings::class] = new DriverSettings(...$names);
167:         }
168: 
169:         return new CompiledSections($settings, $sections->schema, $sections->unsafePaths);
170:     }
171: 
172:     /** @return array<string, string> space id => database driver of its connection */
173:     private static function spaceDrivers(SpaceRegistry $spaces, CompileContext $context): array
174:     {
175:         $drivers = [];
176:         foreach ($spaces->all() as $id => $space) {
177:             $identity = $context->connectionIdentities[$space->connectionName()] ?? '';
178:             $drivers[$id] = str_starts_with($identity, 'unsupported:')
179:                 ? explode('@', substr($identity, strlen('unsupported:')), 2)[0]
180:                 : explode(':', $identity, 2)[0];
181:         }
182: 
183:         return $drivers;
184:     }
185: 
186:     private static function compileSpaces(
187:         SpaceProviders $providers,
188:         StorageSettings $storage,
189:         IdStrategySettings $ids,
190:         ChannelTypeRegistry $channelTypes,
191:         CompileContext $context,
192:         CompiledSections $sections,
193:         bool $schemaActive = false,
194:         CompiledPluginGraph $plugins = new CompiledPluginGraph,
195:     ): SpaceRegistry {
196:         $defaultClass = $providers->default;
197:         $providerClasses = $providers->providers;
198:         $builders = [];
199:         $instances = [];
200:         $register = static function (string $class) use (&$builders, &$instances, $sections): void {
201:             /** @var class-string<ChatSpaceProvider> $class */
202:             $provider = new $class;
203:             $built = $provider->resolve($sections);
204:             $id = $built->getId();
205: 
206:             if ($id === '') {
207:                 throw InvalidConfigurationException::forMessage("Space provider [{$class}] did not set an id.");
208:             }
209: 
210:             if (array_key_exists($id, $builders)) {
211:                 throw InvalidConfigurationException::forMessage("Duplicate space id [{$id}].");
212:             }
213: 
214:             $builders[$id] = $built;
215:             $instances[] = $provider;
216:         };
217: 
218:         $register($defaultClass);
219: 
220:         foreach ($providerClasses as $class) {
221:             if ($class === $defaultClass) {
222:                 continue;
223:             }
224: 
225:             $register($class);
226:         }
227: 
228:         self::assertSpaceSettings($builders);
229: 
230:         $frozen = [];
231: 
232:         foreach ($builders as $id => $builder) {
233:             foreach ($plugins->capabilities as $capability) {
234:                 // An unset feature takes the capability default (built-in feature defaults stay untouched).
235:                 if (! $builder->featureIsSet($capability->id) && $builder->featureEnabled($capability->id) !== $capability->defaultEnabled) {
236:                     $builder->feature($capability->id, $capability->defaultEnabled);
237:                 }
238:             }
239: 
240:             // An alias owns no tables of its own: it names the storage of its target, so it takes the target's prefix.
241:             $aliasOf = $builder->aliasOfId();
242: 
243:             if ($aliasOf !== null && $builder->tablePrefixValue() === null && ! $builder->hasOwnTables() && isset($builders[$aliasOf])) {
244:                 $inherited = $builders[$aliasOf]->tablePrefixValue() ?? ($aliasOf === 'default' ? 'chatom' : null);
245: 
246:                 if ($inherited !== null) {
247:                     $builder->tablePrefix($inherited);
248:                 }
249:             }
250: 
251:             $prefix = $builder->tablePrefixValue();
252: 
253:             if ($prefix !== null) {
254:                 self::assertSqlIdentifier($prefix, "spaces.{$id}.tablePrefix");
255:             }
256: 
257:             $materialized = $builder->materialize(
258:                 tableNames: $storage->tables,
259:                 models: $storage->models,
260:                 defaultIdStrategy: $ids->default->value,
261:                 defaultConnection: $context->defaultConnection,
262:                 defaultMemberModel: $sections->get(ActorSettings::class)->userModel,
263:             );
264: 
265:             foreach ($storage->tables as $key => $unused) {
266:                 self::assertSqlIdentifier($materialized->table($key), "spaces.{$id}.tables.{$key}");
267:             }
268: 
269:             $allowed = $materialized->allowedChannelTypes();
270: 
271:             if ($allowed !== null) {
272:                 foreach ($allowed as $type) {
273:                     if (! $channelTypes->has($type)) {
274:                         throw InvalidConfigurationException::forMessage(
275:                             "Space [{$id}] allows unknown channel type [{$type}].",
276:                         );
277:                     }
278:                 }
279:             }
280: 
281:             if (! $channelTypes->has($materialized->channelTypeKey())) {
282:                 throw InvalidConfigurationException::forMessage(
283:                     "Space [{$id}] uses unknown channel type [{$materialized->channelTypeKey()}].",
284:                 );
285:             }
286: 
287:             $frozen[$id] = $materialized;
288:         }
289: 
290:         self::assertStorageIsolation($frozen, $schemaActive);
291: 
292:         foreach ($instances as $provider) {
293:             $provider->validate($frozen);
294:         }
295: 
296:         return new SpaceRegistry($frozen);
297:     }
298: 
299:     /** @param array<string, Space> $spaces */
300:     private static function assertSpaceSettings(array $spaces): void
301:     {
302:         $journal = new CompileJournal;
303:         foreach ($spaces as $id => $space) {
304:             foreach (['messages.max_length' => [1, 100_000], 'slow_mode' => [0, 86_400]] as $key => [$min, $max]) {
305:                 $value = $space->settingValue($key);
306: 
307:                 if ($value === null) {
308:                     continue;
309:                 }
310:                 $path = "spaces.{$id}.settings.{$key}";
311: 
312:                 if (! is_int($value)) {
313:                     $journal->problem($path, 'must be an integer, got '.get_debug_type($value));
314:                 } elseif ($value < $min || $value > $max) {
315:                     $journal->problem($path, "must be between {$min} and {$max}, got {$value}");
316:                 }
317:             }
318:         }
319:         $problems = $journal->problems();
320: 
321:         if ($problems !== []) {
322:             throw InvalidConfigurationException::fromProblems($problems);
323:         }
324:     }
325: 
326:     /**
327:      * @param  array<string, Space>  $spaces
328:      */
329:     private static function assertStorageIsolation(array $spaces, bool $schemaActive): void
330:     {
331:         $owners = [];
332: 
333:         foreach ($spaces as $id => $space) {
334:             $fingerprint = $space->storageFingerprint();
335:             $aliasOf = $space->aliasOfId();
336: 
337:             if ($aliasOf !== null) {
338:                 if (! array_key_exists($aliasOf, $spaces)) {
339:                     throw InvalidConfigurationException::forMessage(
340:                         "Space [{$id}] aliases unknown space [{$aliasOf}].",
341:                     );
342:                 }
343: 
344:                 $target = $spaces[$aliasOf];
345: 
346:                 if ($target->storageFingerprint() !== $fingerprint) {
347:                     throw InvalidConfigurationException::forMessage(
348:                         "Space [{$id}] aliases [{$aliasOf}] but does not share its storage identity.",
349:                     );
350:                 }
351: 
352:                 continue;
353:             }
354: 
355:             // With active schema components StorageCollisionDetector owns the table-collision check.
356:             if (! $schemaActive && array_key_exists($fingerprint, $owners)) {
357:                 throw SharedStorageException::forMessage(
358:                     "Space [{$id}] shares storage with [{$owners[$fingerprint]}]; name it as an alias with aliasOf() or give it dedicated tables or a distinct connection.",
359:                 );
360:             }
361: 
362:             $owners[$fingerprint] = $id;
363:         }
364:     }
365: 
366:     /**
367:      * @return array<string, array<string, mixed>>
368:      */
369:     private static function capabilityDigest(CapabilityRegistry $capabilities): array
370:     {
371:         $out = [];
372: 
373:         foreach ($capabilities->all() as $spaceId => $spaceCapabilities) {
374:             $states = [];
375: 
376:             foreach ($spaceCapabilities->all() as $name => $state) {
377:                 $states[$name] = $state->value;
378:             }
379: 
380:             ksort($states);
381:             $out[$spaceId] = $states;
382:         }
383: 
384:         ksort($out);
385: 
386:         return $out;
387:     }
388: 
389:     /**
390:      * @param  array<string, Space>  $spaces
391:      * @return array<string, array<string, mixed>>
392:      */
393:     private static function spaceDigest(array $spaces): array
394:     {
395:         $out = [];
396: 
397:         foreach ($spaces as $id => $space) {
398:             $storage = $space->storageIdentity();
399:             $out[$id] = [
400:                 'alias_of' => $space->aliasOfId(),
401:                 'channel_type' => $space->channelTypeKey(),
402:                 'connection' => $storage['connection'],
403:                 'id_strategy' => $space->idStrategyKey(),
404:                 'tables' => [
405:                     'channels' => $storage['channels'],
406:                     'members' => $storage['members'],
407:                     'messages' => $storage['messages'],
408:                 ],
409:             ];
410:         }
411: 
412:         ksort($out);
413: 
414:         return $out;
415:     }
416: 
417:     public static function assertSqlIdentifier(string $name, string $key): void
418:     {
419:         if (strlen($name) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
420:             throw InvalidConfigurationException::forMessage(
421:                 "{$key} [{$name}] is not a valid SQL identifier (letters, digits, underscore; max 63).",
422:             );
423:         }
424:     }
425: 
426:     /**
427:      * @param  array<int|string, mixed>  $payload
428:      */
429:     private static function digest(array $payload): string
430:     {
431:         return hash('sha256', json_encode(
432:             self::canonicalize($payload),
433:             JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
434:         ));
435:     }
436: 
437:     /**
438:      * @param  array<int|string, mixed>  $value
439:      * @return array<int|string, mixed>
440:      */
441:     private static function canonicalize(array $value): array
442:     {
443:         foreach ($value as $key => $item) {
444:             if (is_array($item)) {
445:                 $value[$key] = self::canonicalize($item);
446:             }
447:         }
448: 
449:         ksort($value);
450: 
451:         return $value;
452:     }
453: }

### FINAL SOURCE packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Configuration\Internal\Services;
6: 
7: use Chatom\Actors\Contracts\ActorProvider;
8: use Chatom\Actors\Enums\ActorKind;
9: use Chatom\Configuration\Contracts\ConfigSection;
10: use Chatom\Configuration\Data\CompileContext;
11: use Chatom\Configuration\Internal\Settings\ActorSettings;
12: use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
13: use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
14: use Chatom\Plugins\Internal\CompiledPluginGraph;
15: use Chatom\Plugins\Internal\PluginGraphCompiler;
16: use Chatom\Plugins\Plugins;
17: use Chatom\Schema\Contracts\SchemaComponent;
18: use Chatom\Schema\Internal\Services\ConnectionIdentity;
19: use Chatom\Schema\Internal\Services\SchemaComponentInputs;
20: use Illuminate\Contracts\Foundation\Application;
21: use Illuminate\Database\ConfigurationUrlParser;
22: use Illuminate\Support\Arr;
23: use LogicException;
24: use ReflectionClass;
25: use ReflectionNamedType;
26: 
27: /**
28:  * The only runtime reader of the framework config repository (besides ServiceProvider::register()).
29:  * Collects the registered sections, the config roots they read and the CompileContext, then either
30:  * hydrates the fingerprint-matching cache or compiles.
31:  */
32: final readonly class DefinitionsLoader
33: {
34:     public function __construct(
35:         private Application $app,
36:         private SectionCompiler $sections = new SectionCompiler,
37:     ) {}
38: 
39:     public function load(): RuntimeDefinitions
40:     {
41:         $cache = $this->cache();
42:         [$compiled, , $context, $components, $fingerprint, $graph] = $this->prepare(cache: $cache);
43: 
44:         if ($this->app->bound(UnsafePipelineOverrides::class)) {
45:             return ConfigurationCompiler::build($compiled, $context, $components, $graph);
46:         }
47: 
48:         return $cache->read($fingerprint) ?? ConfigurationCompiler::build($compiled, $context, $components, $graph);
49:     }
50: 
51:     /**
52:      * Compile from the live config with dotted-path overrides, without changing the config or the cache.
53:      *
54:      * @param  array<string, mixed>  $overrides  e.g. ['chatom.ids.default' => 'ulid']
55:      */
56:     public function compileWith(array $overrides): RuntimeDefinitions
57:     {
58:         [$compiled, , $context, $components, , $graph] = $this->prepare($overrides);
59: 
60:         return ConfigurationCompiler::build($compiled, $context, $components, $graph);
61:     }
62: 
63:     /** Compile from the live config and write the cache (chatom:optimize). */
64:     public function optimize(): RuntimeDefinitions
65:     {
66:         if ($this->app->bound(UnsafePipelineOverrides::class)) {
67:             throw new LogicException('Cannot cache definitions with unsafe pipeline overrides.');
68:         }
69:         [$compiled, , $context, $components, $fingerprint, $graph] = $this->prepare();
70:         $definitions = ConfigurationCompiler::build($compiled, $context, $components, $graph);
71:         $this->cache()->write($definitions, $fingerprint);
72: 
73:         return $definitions;
74:     }
75: 
76:     public function cache(): DefinitionsCache
77:     {
78:         return new DefinitionsCache($this->app->bootstrapPath('cache/chatom.php'));
79:     }
80: 
81:     /**
82:      * The one preparation path of load() and optimize(): the plugin graph (from the cache when its key matches, so no
83:      * plugin is instantiated), stage 1 and schema component materialization run before the cache lookup; a cached
84:      * stage 2 is never repeated.
85:      *
86:      * @param  array<string, mixed>  $overrides
87:      * @return array{CompiledSections, array<string, mixed>, CompileContext, list<SchemaComponent>, string, CompiledPluginGraph}
88:      */
89:     private function prepare(array $overrides = [], ?DefinitionsCache $cache = null): array
90:     {
91:         $graph = $this->graph($overrides, $cache);
92:         [$sections, $roots, $context] = $this->inputs($graph);
93:         foreach ($overrides as $path => $value) {
94:             Arr::set($roots, $path, $value);
95:         }
96:         $compiled = ConfigurationCompiler::withPluginContributions($this->sections->compile($sections, $roots, $context), $graph);
97:         $actorKinds = [];
98: 
99:         if ($graph->agents !== []) {
100:             foreach ($compiled->get(ActorSettings::class)->providers as $class) {
101:                 $parameters = [];
102:                 foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
103:                     $type = $parameter->getType();
104: 
105:                     if ($type instanceof ReflectionNamedType && isset($compiled->settings[$type->getName()])) {
106:                         $parameters[$parameter->getName()] = $compiled->settings[$type->getName()];
107:                     }
108:                 }
109:                 $provider = $this->app->makeWith($class, $parameters);
110:                 assert($provider instanceof ActorProvider);
111:                 $actorKinds[$provider->type()] = $provider->kind();
112:             }
113:             $problems = [];
114:             foreach ($graph->agents as $type => $definition) {
115:                 if (($actorKinds[$type] ?? null) !== ActorKind::Agent) {
116:                     $problems[] = "AGENT_ACTOR_PROVIDER {$type} requires a registered ActorKind::Agent provider";
117:                 }
118:                 foreach ($definition->allowedAgentOrigins as $origin) {
119:                     if (($actorKinds[$origin] ?? null) !== ActorKind::Agent) {
120:                         $problems[] = "AGENT_ACTOR_PROVIDER {$origin} in origin allowlist requires an agent provider";
121:                     }
122:                 }
123:             }
124: 
125:             if ($problems !== []) {
126:                 throw InvalidPluginGraphException::fromProblems($problems);
127:             }
128:         }
129:         $codec = new DefinitionsCodec;
130:         $components = [];
131:         foreach ($graph->schemaComponents as $class) {
132:             // The component factory only receives the compiled sections; its result is codec-safe pure data.
133:             $component = $this->app->makeWith($class, ['sections' => $compiled]);
134: 
135:             if (! $component instanceof SchemaComponent) {
136:                 throw new LogicException('Invalid schema component '.$class);
137:             }
138:             $copy = $codec->decode($codec->encode($component, 'schema-components.'.$class));
139: 
140:             if ($copy != $component) {
141:                 throw new LogicException('Schema component does not round-trip: '.$class);
142:             }
143:             $components[] = $copy;
144:         }
145:         PluginGraphCompiler::assertNodeSchemas($graph, $components);
146:         $fingerprint = DefinitionsCache::fingerprint(
147:             $roots,
148:             array_map(static fn (ConfigSection $s): string => $s::class, $sections),
149:             $context,
150:             SchemaComponentInputs::fingerprintPayload($components, $codec),
151:             $codec->encode($graph),
152:         );
153: 
154:         return [$compiled, $roots, $context, $components, $fingerprint, $graph];
155:     }
156: 
157:     /**
158:      * The compiled plugin graph. Its key covers every compiler input without instantiating a plugin
159:      * (DefinitionsCache::graphKey()).
160:      *
161:      * @param  array<string, mixed>  $overrides
162:      */
163:     private function graph(array $overrides, ?DefinitionsCache $cache): CompiledPluginGraph
164:     {
165:         $plugins = Plugins::registered($this->app);
166:         $disabled = array_key_exists('chatom.plugins.disabled', $overrides)
167:             ? $overrides['chatom.plugins.disabled']
168:             : $this->app->make('config')->get('chatom.plugins.disabled', []);
169:         // A malformed value is reported by PluginsSection; the graph compiles without it.
170:         $disabled = is_array($disabled) ? array_values(array_filter($disabled, is_string(...))) : [];
171:         $key = DefinitionsCache::graphKey($plugins, $disabled);
172:         $graph = $cache?->graph($key) ?? (new PluginGraphCompiler)->compile($plugins, $disabled, $key);
173:         SectionRegistrar::bindSettings($this->app, ...$graph->sections);
174: 
175:         return $graph;
176:     }
177: 
178:     /** @return array{list<ConfigSection>, array<string, mixed>, CompileContext} */
179:     private function inputs(CompiledPluginGraph $graph): array
180:     {
181:         /** @var list<ConfigSection> $sections */
182:         $sections = [
183:             ...iterator_to_array($this->app->tagged(SectionRegistrar::TAG), false),
184:             ...array_map(static fn (string $class): ConfigSection => new $class, $graph->sections),
185:         ];
186:         $config = $this->app->make('config');
187:         $roots = [];
188:         foreach ($sections as $section) {
189:             $root = explode('.', $section->key())[0];
190:             $roots[$root] ??= $config->get($root, []);
191:         }
192:         $connections = $config->get('database.connections', []);
193:         $identities = $prefixes = [];
194:         foreach (is_array($connections) ? $connections : [] as $name => $connection) {
195:             $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
196:             $identities[(string) $name] = ConnectionIdentity::of((string) $name, $connection);
197:             $prefixes[(string) $name] = (string) ($connection['prefix'] ?? '');
198:         }
199:         $context = new CompileContext(
200:             environment: (string) $this->app->environment(),
201:             defaultConnection: (string) $config->get('database.default', ''),
202:             connections: is_array($connections) ? array_map(strval(...), array_keys($connections)) : [],
203:             userModelFallback: is_string($model = $config->get('auth.providers.users.model')) ? $model : null,
204:             allowUnsafe: filter_var($config->get('chatom.unsafe.allow_in_production', false), FILTER_VALIDATE_BOOL),
205:             stages: $graph->stages,
206:             unsafePipelineReplacements: $this->app->bound(UnsafePipelineOverrides::class) ? $this->app->make(UnsafePipelineOverrides::class)->replacements() : [],
207:             connectionIdentities: $identities,
208:             connectionPrefixes: $prefixes,
209:         );
210: 
211:         return [$sections, $roots, $context];
212:     }
213: }

### FINAL SOURCE packages/core/src/Plugins/PluginRegistrar.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Plugins;
6: 
7: use Chatom\Agents\Data\AgentDefinition;
8: use Chatom\Attributes\Spi;
9: use Chatom\Capabilities\Data\CapabilityDefinition;
10: use Chatom\Channels\Data\ChannelTypeDefinition;
11: use Chatom\Configuration\Contracts\ConfigSection;
12: use Chatom\Diagnostics\Contracts\HealthCheck;
13: use Chatom\Documents\NodeDefinition;
14: use Chatom\Events\EventFamily;
15: use Chatom\Messages\Contracts\MessageContributor;
16: use Chatom\Messages\Contracts\MessagePurgeMember;
17: use Chatom\Operations\Pipeline\OperationDefinition;
18: use Chatom\Operations\Pipeline\StageDefinition;
19: use Chatom\Outbox\Contracts\OutboxConsumer;
20: use Chatom\Repair\Contracts\ProjectionRebuilder;
21: use Chatom\Retention\Contracts\RetentionPruner;
22: use Chatom\Schema\Contracts\SchemaComponent;
23: use Chatom\Spaces\ChatSpaceProvider;
24: use Chatom\Storage\Contracts\DriverFactory;
25: use Illuminate\Console\Command;
26: use Illuminate\Database\Eloquent\Model;
27: 
28: /**
29:  * Collects one plugin's declarations. Every argument is a class-string, a scalar or a readonly value object, so the
30:  * compiled graph survives the definitions cache round trip. The graph compiler validates everything at once.
31:  */
32: #[Spi(kind: Spi::CALL, since: '1.0')]
33: final class PluginRegistrar
34: {
35:     /** @var array<string, list<mixed>> */
36:     private array $declarations = [];
37: 
38:     public function __construct(public readonly string $plugin) {}
39: 
40:     /** @param class-string<ConfigSection> ...$sections */
41:     public function config(string ...$sections): self
42:     {
43:         return $this->add('config', ...$sections);
44:     }
45: 
46:     /** @param class-string<SchemaComponent> $component  built with the compiled config sections (`sections` argument) */
47:     public function schema(string $component): self
48:     {
49:         return $this->add('schema', $component);
50:     }
51: 
52:     public function stage(StageDefinition $stage): self
53:     {
54:         return $this->add('stages', $stage);
55:     }
56: 
57:     public function operation(OperationDefinition $operation): self
58:     {
59:         return $this->add('operations', $operation);
60:     }
61: 
62:     /** A channel type the host may still override under `chatom.channel_types.<key>`. */
63:     public function channelType(string $key, ChannelTypeDefinition $type): self
64:     {
65:         return $this->add('channelTypes', [$key, $type]);
66:     }
67: 
68:     /** @param class-string<ChatSpaceProvider> $provider */
69:     public function space(string $provider): self
70:     {
71:         return $this->add('spaces', $provider);
72:     }
73: 
74:     public function capability(CapabilityDefinition $capability): self
75:     {
76:         return $this->add('capabilities', $capability);
77:     }
78: 
79:     /**
80:      * @param  'storage'|'push'|'search'|'presence'|'broadcast'  $type
81:      * @param  class-string<DriverFactory>  $factory
82:      * @param  bool  $default  use this driver while the host keeps the core fallback of `chatom.drivers.<type>`
83:      */
84:     public function driver(string $type, string $name, string $factory, bool $default = false): self
85:     {
86:         return $this->add('drivers', [$type, $name, $factory, $default]);
87:     }
88: 
89:     /** Absolute path to a routes file; core loads it inside its API route group (RouteSettings). */
90:     public function routes(string $file): self
91:     {
92:         return $this->add('routes', $file);
93:     }
94: 
95:     /** @param class-string<Command> ...$commands */
96:     public function commands(string ...$commands): self
97:     {
98:         return $this->add('commands', ...$commands);
99:     }
100: 
101:     /** @param class-string<ProjectionRebuilder> $rebuilder */
102:     public function rebuilder(string $rebuilder): self
103:     {
104:         return $this->add('rebuilders', $rebuilder);
105:     }
106: 
107:     /** @param class-string<HealthCheck> $check */
108:     public function healthCheck(string $check): self
109:     {
110:         return $this->add('healthChecks', $check);
111:     }
112: 
113:     /** @param class-string<RetentionPruner> $pruner */
114:     public function pruner(string $pruner): self
115:     {
116:         return $this->add('pruners', $pruner);
117:     }
118: 
119:     /** @param class-string<MessagePurgeMember> $member */
120:     public function purgeMember(string $member): self
121:     {
122:         return $this->add('purgeMembers', $member);
123:     }
124: 
125:     /** @param class-string<OutboxConsumer> $consumer */
126:     public function outboxConsumer(string $consumer): self
127:     {
128:         return $this->add('outboxConsumers', $consumer);
129:     }
130: 
131:     /** @param class-string<MessageContributor> $contributor */
132:     public function messageContributor(string $contributor): self
133:     {
134:         return $this->add('messageContributors', $contributor);
135:     }
136: 
137:     /**
138:      * Default model of a space entity ('badge', 'badge_award', …), scaffolded by `chatom:make-space` as
139:      * "<Space><tableSuffix>"; an explicit `chatom.models.<key>` of the host wins.
140:      *
141:      * @param  class-string<Model>  $model
142:      */
143:     public function spaceEntity(string $key, string $tableSuffix, string $model): self
144:     {
145:         return $this->add('spaceEntities', [$key, $tableSuffix, $model]);
146:     }
147: 
148:     /**
149:      * Default model of `chatom.models.<key>` for an entity the plugin owns ('badge', …); an explicit
150:      * `chatom.models.<key>` of the host wins. The scaffold base model of `chatom:make-space` is spaceEntity().
151:      *
152:      * @param  class-string<Model>  $model
153:      */
154:     public function model(string $key, string $model): self
155:     {
156:         return $this->add('models', [$key, $model]);
157:     }
158: 
159:     /** A versioned document node: its codec, upgrade chain and interaction policy (PLUGIN_DUPLICATE_CONTRIBUTION on a taken slug). */
160:     public function agent(AgentDefinition $agent): self
161:     {
162:         return $this->add('agents', $agent);
163:     }
164: 
165:     public function node(NodeDefinition $node): self
166:     {
167:         return $this->add('nodes', $node);
168:     }
169: 
170:     public function eventFamily(EventFamily $family): self
171:     {
172:         return $this->add('eventFamilies', $family);
173:     }
174: 
175:     /** Telemetry label allowlist extension, e.g. ('failure_class', 'endpoint_disabled', …). */
176:     public function telemetryLabels(string $label, string ...$values): self
177:     {
178:         return $this->add('telemetryLabels', [$label, array_values($values)]);
179:     }
180: 
181:     /**
182:      * @internal Read by the plugin graph compiler.
183:      *
184:      * @return array<string, list<mixed>>
185:      */
186:     public function declarations(): array
187:     {
188:         return $this->declarations;
189:     }
190: 
191:     private function add(string $kind, mixed ...$values): self
192:     {
193:         foreach ($values as $value) {
194:             $this->declarations[$kind][] = $value;
195:         }
196: 
197:         return $this;
198:     }
199: }

### FINAL SOURCE packages/core/src/Plugins/Internal/CompiledPluginGraph.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Plugins\Internal;
6: 
7: use Chatom\Agents\Data\AgentDefinition;
8: use Chatom\Capabilities\Data\CapabilityDefinition;
9: use Chatom\Channels\Data\ChannelTypeDefinition;
10: use Chatom\Documents\NodeDefinition;
11: use Chatom\Events\EventFamily;
12: use Chatom\Operations\Pipeline\OperationDefinition;
13: use Chatom\Operations\Pipeline\StageDefinition;
14: use Chatom\Spaces\ChatSpaceProvider;
15: 
16: /**
17:  * The compiled plugin graph: the merged contributions of the enabled plugins in topological order (ties by id).
18:  * A promoted field of RuntimeDefinitions, so it is read from the chatom:optimize cache without instantiating a plugin.
19:  * Every field is a list of class names, scalars or readonly value objects (DefinitionsCodec round trip).
20:  */
21: final readonly class CompiledPluginGraph
22: {
23:     /**
24:      * @param  array<string, AgentDefinition>  $agents  actor type => definition
25:      * @param  string  $key  fingerprint of the compiler inputs (registered classes, disabled ids)
26:      * @param  list<string>  $order  enabled plugin ids, dependencies first
27:      * @param  array<string, string>  $packages  enabled plugin id => Composer package
28:      * @param  array<string, list<string>>  $databases  enabled plugin id => supported database drivers (empty = all)
29:      * @param  list<string>  $disabled
30:      * @param  list<class-string>  $sections
31:      * @param  list<class-string>  $schemaComponents  core and audit components first
32:      * @param  list<StageDefinition>  $stages
33:      * @param  array<string, string>  $stageOwners  stage id => plugin id
34:      * @param  list<OperationDefinition>  $operations
35:      * @param  array<string, string>  $operationOwners  operation id => plugin id
36:      * @param  array<string, ChannelTypeDefinition>  $channelTypes
37:      * @param  list<class-string<ChatSpaceProvider>>  $spaces
38:      * @param  list<CapabilityDefinition>  $capabilities
39:      * @param  array<string, array<string, class-string>>  $drivers  type => name => DriverFactory
40:      * @param  array<string, string>  $driverDefaults  type => name
41:      * @param  list<string>  $routes
42:      * @param  list<class-string>  $commands
43:      * @param  list<class-string>  $rebuilders
44:      * @param  list<class-string>  $healthChecks
45:      * @param  list<class-string>  $pruners
46:      * @param  list<class-string>  $purgeMembers
47:      * @param  list<class-string>  $outboxConsumers
48:      * @param  list<class-string>  $messageContributors
49:      * @param  array<string, array{0: string, 1: class-string}>  $spaceEntities  key => [table suffix, model] (chatom:make-space)
50:      * @param  array<string, class-string>  $models  default `chatom.models` of plugin space entities (host config wins)
51:      * @param  list<EventFamily>  $eventFamilies
52:      * @param  array<string, list<string>>  $telemetryLabels
53:      * @param  array<string, NodeDefinition>  $nodes  slug => definition, core nodes first
54:      * @param  array<string, string>  $nodeOwners  slug => plugin id ('core' for built-in nodes)
55:      * @param  array<class-string, string>  $schemaOwners  schema component class => plugin id of the enabled plugins
56:      */
57:     public function __construct(
58:         public string $key = '',
59:         public array $order = [],
60:         public array $packages = [],
61:         public array $databases = [],
62:         public array $disabled = [],
63:         public array $sections = [],
64:         public array $schemaComponents = [],
65:         public array $stages = [],
66:         public array $stageOwners = [],
67:         public array $operations = [],
68:         public array $operationOwners = [],
69:         public array $channelTypes = [],
70:         public array $spaces = [],
71:         public array $capabilities = [],
72:         public array $drivers = [],
73:         public array $driverDefaults = [],
74:         public array $routes = [],
75:         public array $commands = [],
76:         public array $rebuilders = [],
77:         public array $healthChecks = [],
78:         public array $pruners = [],
79:         public array $purgeMembers = [],
80:         public array $outboxConsumers = [],
81:         public array $messageContributors = [],
82:         public array $spaceEntities = [],
83:         public array $models = [],
84:         public array $eventFamilies = [],
85:         public array $telemetryLabels = [],
86:         public array $nodes = [],
87:         public array $nodeOwners = [],
88:         public array $schemaOwners = [],
89:         public array $agents = [],
90:     ) {}
91: 
92:     /** @return list<string> capability ids contributed by the enabled plugins */
93:     public function capabilityIds(): array
94:     {
95:         return array_map(static fn (CapabilityDefinition $capability): string => $capability->id, $this->capabilities);
96:     }
97: 
98:     public function capability(string $id): ?CapabilityDefinition
99:     {
100:         foreach ($this->capabilities as $capability) {
101:             if ($capability->id === $id) {
102:                 return $capability;
103:             }
104:         }
105: 
106:         return null;
107:     }
108: 
109:     /** @return class-string|null */
110:     public function driver(string $type, string $name): ?string
111:     {
112:         return $this->drivers[$type][$name] ?? null;
113:     }
114: }

### FINAL SOURCE packages/core/src/Plugins/Internal/PluginGraphCompiler.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Plugins\Internal;
6: 
7: use Chatom\Agents\Contracts\AgentHandler;
8: use Chatom\Agents\Contracts\TriggerPolicy;
9: use Chatom\Agents\Data\AgentDefinition;
10: use Chatom\Attributes\Spi;
11: use Chatom\Capabilities\Contracts\CapabilityEvaluator;
12: use Chatom\Capabilities\Data\CapabilityDefinition;
13: use Chatom\Capabilities\Enums\Capability;
14: use Chatom\Channels\Data\ChannelTypeDefinition;
15: use Chatom\Configuration\Contracts\ConfigSection;
16: use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
17: use Chatom\Diagnostics\Contracts\HealthCheck;
18: use Chatom\Documents\Contracts\ExtensionHandler;
19: use Chatom\Documents\Contracts\NodeCodec;
20: use Chatom\Documents\Contracts\NodeUpgrader;
21: use Chatom\Documents\Internal\LinkCardCodec;
22: use Chatom\Documents\NodeDefinition;
23: use Chatom\Events\EventFamily;
24: use Chatom\Events\EventFamilyRegistry;
25: use Chatom\Messages\Contracts\MessageContributor;
26: use Chatom\Messages\Contracts\MessagePurgeMember;
27: use Chatom\Operations\Contracts\ReceiptPolicy;
28: use Chatom\Operations\Pipeline\OperationDefinition;
29: use Chatom\Operations\Pipeline\StageDefinition;
30: use Chatom\Outbox\Contracts\OutboxConsumer;
31: use Chatom\Plugins\Contracts\Plugin;
32: use Chatom\Plugins\Exceptions\InvalidPluginException;
33: use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
34: use Chatom\Plugins\PluginManifest;
35: use Chatom\Plugins\PluginRegistrar;
36: use Chatom\Repair\Contracts\ProjectionRebuilder;
37: use Chatom\Retention\Contracts\RetentionPruner;
38: use Chatom\Schema\Contracts\SchemaComponent;
39: use Chatom\Schema\Internal\Components\AuditSchemaComponent;
40: use Chatom\Schema\Internal\Components\CoreSchemaComponent;
41: use Chatom\Spaces\ChatSpaceProvider;
42: use Chatom\Storage\Contracts\DriverFactory;
43: use Illuminate\Console\Command;
44: use Illuminate\Database\Eloquent\Model;
45: use ReflectionClass;
46: 
47: /**
48:  * Compiles the registered plugins into one CompiledPluginGraph:
49:  *
50:  *   1. instantiate each class with `new $class()` and collect manifest + registrar declarations;
51:  *   2. validate ids, disabled ids, requires/optional edges, namespaces and contribution keys — every problem
52:  *      of every plugin is reported in one InvalidPluginGraphException, sorted;
53:  *   3. order the enabled plugins topologically (requires ∪ present optional), ties broken by id;
54:  *   4. merge their contributions in that order.
55:  *
56:  * Pure apart from autoloading: no container, no config, no I/O. The registration order never matters.
57:  */
58: final class PluginGraphCompiler
59: {
60:     /** @var list<string> */
61:     public const array DRIVER_TYPES = ['storage', 'push', 'search', 'presence', 'broadcast'];
62: 
63:     /** Core contributions compiled into every graph; not a plugin. @var list<class-string<SchemaComponent>> */
64:     public const array CORE_SCHEMA_COMPONENTS = [CoreSchemaComponent::class, AuditSchemaComponent::class];
65: 
66:     /** `vendor.kind`, the slug of a document node. */
67:     private const string NODE_SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/';
68: 
69:     /** Class-string contributions: registrar kind => required parent type. */
70:     private const array CLASS_KINDS = [
71:         'config' => ConfigSection::class,
72:         'schema' => SchemaComponent::class,
73:         'spaces' => ChatSpaceProvider::class,
74:         'commands' => Command::class,
75:         'rebuilders' => ProjectionRebuilder::class,
76:         'healthChecks' => HealthCheck::class,
77:         'pruners' => RetentionPruner::class,
78:         'purgeMembers' => MessagePurgeMember::class,
79:         'outboxConsumers' => OutboxConsumer::class,
80:         'messageContributors' => MessageContributor::class,
81:     ];
82: 
83:     /** @var list<string> */
84:     private array $problems = [];
85: 
86:     /**
87:      * Built-in document nodes compiled into every graph; not a plugin.
88:      *
89:      * @return list<NodeDefinition>
90:      */
91:     public static function coreNodes(): array
92:     {
93:         return [NodeDefinition::make('chatom.link-card')->codec(LinkCardCodec::class)];
94:     }
95: 
96:     /**
97:      * @param  list<class-string>  $plugins  Plugins::registered()
98:      * @param  list<string>  $disabled  chatom.plugins.disabled
99:      *
100:      * @throws InvalidPluginException a plugin class or manifest is malformed
101:      * @throws InvalidPluginGraphException
102:      */
103:     public function compile(array $plugins, array $disabled = [], string $key = ''): CompiledPluginGraph
104:     {
105:         $this->problems = [];
106:         $nodes = $this->nodes($plugins);
107:         $disabled = array_values(array_unique($disabled));
108:         sort($disabled, SORT_STRING);
109: 
110:         foreach ($disabled as $id) {
111:             if (! isset($nodes[$id])) {
112:                 $this->problems[] = "PLUGIN_UNKNOWN_DISABLED {$id}";
113:             }
114:         }
115: 
116:         $enabled = array_diff_key($nodes, array_flip($disabled));
117:         $dependencies = $this->dependencies($nodes, $enabled, $disabled);
118:         $order = $this->order($dependencies);
119: 
120:         foreach ($enabled as $id => $node) {
121:             $this->checkContributions($id, $node);
122:         }
123: 
124:         $graph = $this->merge($key, $order, $enabled, $disabled);
125: 
126:         if ($this->problems !== []) {
127:             throw InvalidPluginGraphException::fromProblems($this->problems);
128:         }
129: 
130:         return $graph;
131:     }
132: 
133:     /**
134:      * PLUGIN_DATABASE: every space connection driver must be supported by each enabled plugin that limits databases.
135:      *
136:      * @param  array<string, string>  $spaceDrivers  space id => database driver
137:      *
138:      * @throws InvalidPluginGraphException
139:      */
140:     public static function assertDatabases(CompiledPluginGraph $graph, array $spaceDrivers): void
141:     {
142:         $problems = [];
143:         foreach ($graph->databases as $id => $databases) {
144:             if ($databases === []) {
145:                 continue;
146:             }
147:             foreach ($spaceDrivers as $space => $driver) {
148:                 if (! in_array($driver, $databases, true)) {
149:                     $problems[] = "PLUGIN_DATABASE {$id} does not support [{$driver}] of space [{$space}] (supports ".implode(', ', $databases).')';
150:                 }
151:             }
152:         }
153: 
154:         if ($problems !== []) {
155:             throw InvalidPluginGraphException::fromProblems($problems);
156:         }
157:     }
158: 
159:     /**
160:      * NODE_CHILD_STATE: the `schemaComponent` id of a child-state node must be the id of a schema component of the
161:      * same plugin. Needs the built components (an id comes from an instance), so the definitions loader runs it after
162:      * building them.
163:      *
164:      * @param  list<SchemaComponent>  $components  built from `$graph->schemaComponents`, same order
165:      *
166:      * @throws InvalidPluginGraphException
167:      */
168:     public static function assertNodeSchemas(CompiledPluginGraph $graph, array $components): void
169:     {
170:         $ids = [];
171:         foreach ($graph->schemaComponents as $index => $class) {
172:             if (isset($components[$index], $graph->schemaOwners[$class])) {
173:                 $ids[$graph->schemaOwners[$class]][] = $components[$index]->id();
174:             }
175:         }
176:         $problems = [];
177:         foreach ($graph->nodes as $slug => $definition) {
178:             $owner = $graph->nodeOwners[$slug] ?? 'core';
179: 
180:             if ($definition->schemaComponent === null || in_array($definition->schemaComponent, $ids[$owner] ?? [], true)) {
181:                 continue;
182:             }
183:             $problems[] = "NODE_CHILD_STATE {$owner} node {$slug} schemaComponent [{$definition->schemaComponent}] is not a schema component of the plugin (it has: ".implode(', ', $ids[$owner] ?? ['none']).')';
184:         }
185: 
186:         if ($problems !== []) {
187:             throw InvalidPluginGraphException::fromProblems($problems);
188:         }
189:     }
190: 
191:     /** Segment an operation id of the plugin starts with: 'chatom.forum' → 'forum', 'acme.badge' → 'badge'. */
192:     public static function operationSegment(string $pluginId): string
193:     {
194:         $parts = explode('.', $pluginId);
195: 
196:         return end($parts);
197:     }
198: 
199:     /**
200:      * @param  list<class-string>  $plugins
201:      * @return array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}>
202:      */
203:     private function nodes(array $plugins): array
204:     {
205:         $nodes = [];
206:         $classes = [];
207:         sort($plugins, SORT_STRING);
208: 
209:         foreach ($plugins as $class) {
210:             $plugin = $this->instantiate($class);
211:             $manifest = $plugin->manifest();
212:             $registrar = new PluginRegistrar($manifest->id);
213:             $plugin->register($registrar);
214:             $classes[$manifest->id][] = $class;
215: 
216:             if (count($classes[$manifest->id]) > 1) {
217:                 $this->problems[] = "PLUGIN_DUPLICATE_ID {$manifest->id} (".implode(', ', $classes[$manifest->id]).')';
218: 
219:                 continue;
220:             }
221: 
222:             if ($this->reserved($manifest->id) && ! str_starts_with($class, 'Chatom\\')) {
223:                 $this->problems[] = "PLUGIN_RESERVED_ID {$manifest->id} ({$class})";
224:             }
225: 
226:             $nodes[$manifest->id] = ['class' => $class, 'manifest' => $manifest, 'declarations' => $registrar->declarations()];
227:         }
228: 
229:         ksort($nodes, SORT_STRING);
230: 
231:         return $nodes;
232:     }
233: 
234:     /**
235:      * A class of the core package (not another first-party package) marked #[Spi].
236:      *
237:      * @param  ReflectionClass<object>  $class
238:      */
239:     private function isCoreSpi(ReflectionClass $class): bool
240:     {
241:         $core = dirname((string) new ReflectionClass(Plugin::class)->getFileName(), 3).DIRECTORY_SEPARATOR;
242: 
243:         return str_starts_with($class->getName(), 'Chatom\\')
244:             && str_starts_with((string) $class->getFileName(), $core)
245:             && $class->getAttributes(Spi::class) !== [];
246:     }
247: 
248:     private function reserved(string $id): bool
249:     {
250:         return str_starts_with($id, 'chatom.') || str_starts_with($id, 'core') || str_starts_with($id, 'legacy.');
251:     }
252: 
253:     /** @param class-string $class */
254:     private function instantiate(string $class): Plugin
255:     {
256:         if (! is_a($class, Plugin::class, true)) {
257:             throw InvalidPluginException::notAPlugin($class);
258:         }
259:         $reflection = new ReflectionClass($class);
260: 
261:         if (! $reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
262:             throw InvalidPluginException::constructor($class);
263:         }
264: 
265:         return new $class;
266:     }
267: 
268:     /**
269:      * Edges of the enabled plugins: requires (must be registered and enabled) ∪ optional present and enabled.
270:      *
271:      * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}>  $nodes
272:      * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}>  $enabled
273:      * @param  list<string>  $disabled
274:      * @return array<string, list<string>> plugin id => ids it depends on
275:      */
276:     private function dependencies(array $nodes, array $enabled, array $disabled): array
277:     {
278:         $dependencies = [];
279:         foreach ($enabled as $id => $node) {
280:             $dependencies[$id] = [];
281:             foreach ($node['manifest']->requires as $required) {
282:                 if (! isset($nodes[$required])) {
283:                     $this->problems[] = "PLUGIN_REQUIRES_MISSING {$id} → {$required}";
284:                 } elseif (in_array($required, $disabled, true)) {
285:                     $this->problems[] = "PLUGIN_REQUIRES_DISABLED {$id} → {$required}";
286:                 } else {
287:                     $dependencies[$id][] = $required;
288:                 }
289:             }
290:             foreach ($node['manifest']->optional as $optional) {
291:                 if (isset($enabled[$optional])) {
292:                     $dependencies[$id][] = $optional;
293:                 }
294:             }
295:             $dependencies[$id] = array_values(array_unique($dependencies[$id]));
296:             sort($dependencies[$id], SORT_STRING);
297:         }
298: 
299:         return $dependencies;
300:     }
301: 
302:     /**
303:      * Kahn's algorithm, dependencies first, ready ids taken in strcmp order.
304:      *
305:      * @param  array<string, list<string>>  $dependencies
306:      * @return list<string>
307:      */
308:     private function order(array $dependencies): array
309:     {
310:         $remaining = $dependencies;
311:         $order = [];
312: 
313:         while ($remaining !== []) {
314:             $ready = array_keys(array_filter(
315:                 $remaining,
316:                 static fn (array $deps): bool => array_diff($deps, $order) === [],
317:             ));
318: 
319:             if ($ready === []) {
320:                 $this->problems[] = 'PLUGIN_CYCLE '.implode(' → ', $this->cycle($remaining));
321: 
322:                 break;
323:             }
324:             sort($ready, SORT_STRING);
325:             $order[] = $ready[0];
326:             unset($remaining[$ready[0]]);
327:         }
328: 
329:         return $order;
330:     }
331: 
332:     /**
333:      * The first cycle reached from the smallest blocked id, e.g. [acme.a, acme.b, acme.a].
334:      *
335:      * @param  array<string, list<string>>  $remaining
336:      * @return list<string>
337:      */
338:     private function cycle(array $remaining): array
339:     {
340:         $ids = array_keys($remaining);
341:         sort($ids, SORT_STRING);
342:         $path = [$ids[0]];
343: 
344:         while (true) {
345:             $next = null;
346:             foreach ($remaining[end($path)] ?? [] as $dependency) {
347:                 if (isset($remaining[$dependency])) {
348:                     $next = $dependency;
349: 
350:                     break;
351:                 }
352:             }
353: 
354:             if ($next === null) {
355:                 return $path;
356:             }
357:             $seen = array_search($next, $path, true);
358: 
359:             if ($seen !== false) {
360:                 return [...array_slice($path, $seen), $next];
361:             }
362:             $path[] = $next;
363:         }
364:     }
365: 
366:     /** @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node */
367:     private function checkContributions(string $id, array $node): void
368:     {
369:         $declarations = $node['declarations'];
370: 
371:         foreach (self::CLASS_KINDS as $kind => $parent) {
372:             foreach ($declarations[$kind] ?? [] as $class) {
373:                 $this->checkClass($id, $node, $kind, $class, $parent);
374:             }
375:         }
376: 
377:         foreach ($declarations['stages'] ?? [] as $stage) {
378:             if (! $stage instanceof StageDefinition) {
379:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} stage";
380: 
381:                 continue;
382:             }
383: 
384:             if ($stage->handler !== null) {
385:                 $this->checkNamespace($id, $node, 'stage', $stage->handler);
386:             }
387:         }
388: 
389:         foreach ($declarations['operations'] ?? [] as $operation) {
390:             if (! $operation instanceof OperationDefinition) {
391:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} operation";
392: 
393:                 continue;
394:             }
395:             $segment = self::operationSegment($id);
396: 
397:             if (! str_starts_with($operation->id, $segment.'.')) {
398:                 $this->problems[] = "PLUGIN_FOREIGN_OPERATION {$id} operation {$operation->id} must start with \"{$segment}.\"";
399:             }
400: 
401:             if ($operation->command === null || ! class_exists($operation->command)) {
402:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} operation {$operation->id} names no command class";
403:             } else {
404:                 $this->checkNamespace($id, $node, 'operation', $operation->command);
405:             }
406: 
407:             if ($operation->receipts !== null) {
408:                 $this->checkClass($id, $node, 'operation', $operation->receipts, ReceiptPolicy::class);
409:             }
410:         }
411: 
412:         $agents = [];
413:         foreach ($declarations['agents'] ?? [] as $definition) {
414:             if (! $definition instanceof AgentDefinition) {
415:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent";
416: 
417:                 continue;
418:             }
419: 
420:             if (isset($agents[$definition->actorType])) {
421:                 $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION agent {$definition->actorType} ({$id}, {$id})";
422:             }
423:             $agents[$definition->actorType] = true;
424: 
425:             if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $definition->actorType) !== 1 || $definition->maxDepth < 1 || $definition->maxDepth > 100) {
426:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent type or maxDepth";
427:             }
428:             foreach ($definition->allowedAgentOrigins as $origin) {
429:                 if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $origin) !== 1) {
430:                     $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent origin allowlist";
431:                 }
432:             }
433:             $this->checkClass($id, $node, 'agent handler', $definition->handler, AgentHandler::class);
434:             $this->checkClass($id, $node, 'agent trigger', $definition->trigger, TriggerPolicy::class);
435:             foreach ([$definition->handler, $definition->trigger] as $class) {
436:                 if (! class_exists($class) || ! new ReflectionClass($class)->isInstantiable()) {
437:                     $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent {$class} must be concrete";
438:                 }
439:             }
440:         }
441: 
442:         $slugs = [];
443:         foreach ($declarations['nodes'] ?? [] as $definition) {
444:             if (! $definition instanceof NodeDefinition) {
445:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node";
446: 
447:                 continue;
448:             }
449: 
450:             if (isset($slugs[$definition->slug])) {
451:                 $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION node {$definition->slug} ({$id}, {$id})";
452:             }
453:             $slugs[$definition->slug] = true;
454:             $this->checkNode($id, $node, $definition);
455:         }
456: 
457:         foreach ($declarations['capabilities'] ?? [] as $capability) {
458:             if (! $capability instanceof CapabilityDefinition || preg_match('/^[a-z][a-z0-9_]*$/', $capability->id) !== 1) {
459:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} capability";
460: 
461:                 continue;
462:             }
463: 
464:             if ($capability->evaluator !== null) {
465:                 $this->checkClass($id, $node, 'capability', $capability->evaluator, CapabilityEvaluator::class);
466:             }
467:         }
468: 
469:         foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory]) {
470:             if (! in_array($type, self::DRIVER_TYPES, true) || preg_match('/^[a-z][a-z0-9_-]*$/', (string) $name) !== 1) {
471:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} driver {$type}:{$name}";
472: 
473:                 continue;
474:             }
475:             $this->checkClass($id, $node, 'driver', $factory, DriverFactory::class);
476:         }
477: 
478:         foreach ($declarations['spaceEntities'] ?? [] as [, , $model]) {
479:             $this->checkClass($id, $node, 'spaceEntity', $model, Model::class);
480:         }
481: 
482:         foreach ($declarations['models'] ?? [] as [$key, $model]) {
483:             if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $key) !== 1) {
484:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} model {$key}";
485: 
486:                 continue;
487:             }
488:             $this->checkClass($id, $node, 'model', $model, Model::class);
489:         }
490: 
491:         foreach ($declarations['routes'] ?? [] as $file) {
492:             if (! is_string($file) || preg_match('#^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $file) !== 1 || ! is_file($file)) {
493:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} routes ".(is_string($file) ? $file : get_debug_type($file)).' is not an absolute path to a file';
494:             }
495:         }
496: 
497:         foreach ($declarations['channelTypes'] ?? [] as [$key, $type]) {
498:             if (! $type instanceof ChannelTypeDefinition || preg_match('/^[a-z][a-z0-9_]*$/', (string) $key) !== 1) {
499:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelType {$key}";
500:             }
501:         }
502: 
503:         foreach ($declarations['eventFamilies'] ?? [] as $family) {
504:             if (! $family instanceof EventFamily) {
505:                 $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily";
506:             }
507:         }
508:     }
509: 
510:     /**
511:      * One node definition: slug and version, codec, upgrade chain (NODE_UPGRADE_CHAIN), child state
512:      * (NODE_CHILD_STATE) and handler (NODE_HANDLER).
513:      *
514:      * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node
515:      */
516:     private function checkNode(string $id, array $node, NodeDefinition $definition): void
517:     {
518:         $slug = $definition->slug;
519: 
520:         if (preg_match(self::NODE_SLUG, $slug) !== 1) {
521:             $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} slug must be a lowercase vendor.kind";
522:         }
523: 
524:         if ($definition->version < 1) {
525:             $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} version must be at least 1";
526:         }
527: 
528:         if ($definition->codec !== null) {
529:             $this->checkNodeClass($id, $node, 'PLUGIN_INVALID_CONTRIBUTION', "node {$slug} codec", 'node codec', $definition->codec, NodeCodec::class, instantiable: true);
530:         }
531:         $this->checkUpgraders($id, $node, $definition);
532:         $this->checkChildState($id, $node, $definition);
533: 
534:         if ($definition->handler !== null) {
535:             $this->checkNodeClass($id, $node, 'NODE_HANDLER', "node {$slug} handler", 'node handler', $definition->handler, ExtensionHandler::class, instantiable: false);
536:         }
537:     }
538: 
539:     /**
540:      * A node's codec, upgrader or handler: a class of the required type inside the plugin namespace, and — for codecs
541:      * and upgraders, which are created with `new` — instantiable without arguments. Takes mixed because a plugin may
542:      * pass anything at runtime. Returns whether the class is usable.
543:      *
544:      * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node
545:      * @param  class-string  $parent
546:      */
547:     private function checkNodeClass(string $id, array $node, string $code, string $label, string $kind, mixed $class, string $parent, bool $instantiable): bool
548:     {
549:         if (! is_string($class) || ! is_a($class, $parent, true)) {
550:             $this->problems[] = "{$code} {$id} {$label} ".(is_string($class) ? $class : get_debug_type($class))." is not a {$parent}";
551: 
552:             return false;
553:         }
554:         $this->checkNamespace($id, $node, $kind, $class);
555: 
556:         if ($instantiable && ! $this->instantiable($class)) {
557:             $this->problems[] = "{$code} {$id} {$label} {$class} must be instantiable without arguments";
558: 
559:             return false;
560:         }
561: 
562:         return true;
563:     }
564: 
565:     /**
566:      * NODE_UPGRADE_CHAIN: the upgraders cover exactly 1 … version-1, one step each, in order.
567:      *
568:      * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node
569:      */
570:     private function checkUpgraders(string $id, array $node, NodeDefinition $definition): void
571:     {
572:         $slug = $definition->slug;
573:         $steps = max(0, $definition->version - 1);
574: 
575:         if (count($definition->upgraders) !== $steps) {
576:             $this->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} version {$definition->version} needs {$steps} upgraders (one per past version), got ".count($definition->upgraders);
577:         }
578: 
579:         foreach ($definition->upgraders as $index => $upgrader) {
580:             if (! $this->checkNodeClass($id, $node, 'NODE_UPGRADE_CHAIN', "node {$slug} upgrader", 'node upgrader', $upgrader, NodeUpgrader::class, instantiable: true)) {
581:                 continue;
582:             }
583:             $from = (new $upgrader)->from();
584: 
585:             if ($from !== $index + 1) {
586:                 $this->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} upgrader {$upgrader} at position ".($index + 1)." upgrades from version {$from}, expected ".($index + 1);
587:             }
588:         }
589:     }
590: 
591:     /**
592:      * NODE_CHILD_STATE: child state needs a typed model and the id of a schema component of the same plugin (assertNodeSchemas()
593:      * proves the id exists once the components are built) and stays at version 1, because an upgrade chain rewrites the
594:      * node data only, never the child rows; no other storage may declare either.
595:      *
596:      * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node
597:      */
598:     private function checkChildState(string $id, array $node, NodeDefinition $definition): void
599:     {
600:         $slug = $definition->slug;
601: 
602:         if (! $definition->usesChildState()) {
603:             if ($definition->stateModel !== null || $definition->schemaComponent !== null) {
604:                 $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} storage {$definition->storage->value} must not declare a stateModel or schemaComponent";
605:             }
606: 
607:             return;
608:         }
609: 
610:         if ($definition->version > 1 || $definition->upgraders !== []) {
611:             $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage must stay at version 1 without upgraders: stored child rows are not upgraded";
612:         }
613: 
614:         if ($definition->stateModel === null || ! is_a($definition->stateModel, Model::class, true)) {
615:             $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires a stateModel that is an Eloquent model";
616:         } else {
617:             $this->checkNamespace($id, $node, 'node state model', $definition->stateModel);
618:         }
619: 
620:         if ($definition->schemaComponent === null || preg_match('/^[a-z][a-z0-9_]{0,23}$/', $definition->schemaComponent) !== 1) {
621:             $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires the schemaComponent id of a schema component of the same plugin";
622:         }
623:     }
624: 
625:     private function instantiable(string $class): bool
626:     {
627:         if (! class_exists($class)) {
628:             return false;
629:         }
630:         $reflection = new ReflectionClass($class);
631: 
632:         return $reflection->isInstantiable() && ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
633:     }
634: 
635:     /** @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node */
636:     private function checkClass(string $id, array $node, string $kind, mixed $class, string $parent): void
637:     {
638:         if (! is_string($class) || ! is_a($class, $parent, true)) {
639:             $name = is_string($class) ? $class : get_debug_type($class);
640:             $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} {$kind} {$name} is not a {$parent}";
641: 
642:             return;
643:         }
644:         $this->checkNamespace($id, $node, $kind, $class);
645:     }
646: 
647:     /**
648:      * D-P08-07: a contributed class lives under the plugin's namespace root (its first two segments) or is a core
649:      * #[Spi] class.
650:      *
651:      * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}  $node
652:      */
653:     private function checkNamespace(string $id, array $node, string $kind, string $class): void
654:     {
655:         $segments = explode('\\', ltrim($node['class'], '\\'));
656:         $root = implode('\\', array_slice($segments, 0, max(1, min(2, count($segments) - 1)))).'\\';
657:         $class = ltrim($class, '\\');
658: 
659:         if (str_starts_with($class, $root)) {
660:             return;
661:         }
662: 
663:         if ((class_exists($class) || interface_exists($class)) && $this->isCoreSpi(new ReflectionClass($class))) {
664:             return;
665:         }
666: 
667:         $this->problems[] = "PLUGIN_FOREIGN_NAMESPACE {$id} {$kind} {$class} is outside {$root}";
668:     }
669: 
670:     /**
671:      * @param  list<string>  $order
672:      * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>}>  $enabled
673:      * @param  list<string>  $disabled
674:      */
675:     private function merge(string $key, array $order, array $enabled, array $disabled): CompiledPluginGraph
676:     {
677:         $owners = [];
678:         foreach (EventFamilyRegistry::withDefaults()->all() as $family) {
679:             $owners['event family'][$family->family] = 'core';
680:         }
681:         foreach ([Capability::Reactions, Capability::Pins, Capability::ExtensionChildStorage] as $capability) {
682:             $owners['capability'][$capability->value] = 'core';
683:         }
684:         foreach (ConfigurationCompiler::DRIVER_FALLBACKS as $type => $builtin) {
685:             $owners['driver']["{$type}:{$builtin}"] = 'core';
686:         }
687:         $claim = function (string $kind, string $contribution, string $id) use (&$owners): bool {
688:             $existing = $owners[$kind][$contribution] ?? null;
689: 
690:             if ($existing !== null && $existing !== $id) {
691:                 $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION {$kind} {$contribution} ({$existing}, {$id})";
692: 
693:                 return false;
694:             }
695:             $owners[$kind][$contribution] = $id;
696: 
697:             return $existing === null;
698:         };
699:         $lists = array_fill_keys(['sections', 'spaces', 'commands', 'rebuilders', 'healthChecks', 'pruners', 'purgeMembers', 'outboxConsumers', 'messageContributors', 'routes'], []);
700:         $listKinds = ['config' => 'sections', 'spaces' => 'spaces', 'commands' => 'commands', 'rebuilders' => 'rebuilders', 'healthChecks' => 'healthChecks', 'pruners' => 'pruners', 'purgeMembers' => 'purgeMembers', 'outboxConsumers' => 'outboxConsumers', 'messageContributors' => 'messageContributors', 'routes' => 'routes'];
701:         $unique = ['config' => 'config section', 'commands' => 'command'];
702:         $schema = self::CORE_SCHEMA_COMPONENTS;
703:         $stages = $stageOwners = $operations = $operationOwners = $channelTypes = $capabilities = [];
704:         $nodes = $nodeOwners = $schemaOwners = $agents = [];
705:         foreach (self::coreNodes() as $core) {
706:             $owners['node'][$core->slug] = 'core';
707:             $nodes[$core->slug] = $core;
708:             $nodeOwners[$core->slug] = 'core';
709:         }
710:         $drivers = $driverDefaults = $spaceEntities = $models = $eventFamilies = $telemetry = $packages = $databases = [];
711: 
712:         foreach ($order as $id) {
713:             $node = $enabled[$id];
714:             $declarations = $node['declarations'];
715: 
716:             $packages[$id] = $node['manifest']->package;
717:             $databases[$id] = $node['manifest']->databases;
718: 
719:             foreach ($listKinds as $kind => $field) {
720:                 foreach ($declarations[$kind] ?? [] as $value) {
721:                     if (! is_string($value) || in_array($value, $lists[$field], true) && ! isset($unique[$kind])) {
722:                         continue;
723:                     }
724: 
725:                     if (isset($unique[$kind]) && ! $claim($unique[$kind], $value, $id)) {
726:                         continue;
727:                     }
728:                     $lists[$field][] = $value;
729:                 }
730:             }
731: 
732:             foreach ($declarations['schema'] ?? [] as $component) {
733:                 if (is_string($component) && $claim('schema component', $component, $id) && ! in_array($component, $schema, true)) {
734:                     $schema[] = $component;
735:                     $schemaOwners[$component] = $id;
736:                 }
737:             }
738: 
739:             foreach ($declarations['stages'] ?? [] as $stage) {
740:                 if ($stage instanceof StageDefinition) {
741:                     $claim('stage', $stage->id, $id);
742:                     $stages[] = $stage;
743:                     $stageOwners[$stage->id] ??= $id;
744:                 }
745:             }
746: 
747:             foreach ($declarations['operations'] ?? [] as $operation) {
748:                 if ($operation instanceof OperationDefinition && $claim('operation', $operation->id, $id)) {
749:                     $operations[] = $operation;
750:                     $operationOwners[$operation->id] = $id;
751:                 }
752:             }
753: 
754:             foreach ($declarations['channelTypes'] ?? [] as [$type, $definition]) {
755:                 if ($definition instanceof ChannelTypeDefinition && $claim('channel type', (string) $type, $id)) {
756:                     $channelTypes[(string) $type] = $definition;
757:                 }
758:             }
759: 
760:             foreach ($declarations['capabilities'] ?? [] as $capability) {
761:                 if ($capability instanceof CapabilityDefinition && $claim('capability', $capability->id, $id)) {
762:                     $capabilities[] = $capability;
763:                 }
764:             }
765: 
766:             foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory, $default]) {
767:                 if (! is_string($type) || ! is_string($name) || ! is_string($factory)) {
768:                     continue;
769:                 }
770: 
771:                 if ($claim('driver', "{$type}:{$name}", $id)) {
772:                     $drivers[$type][$name] = $factory;
773:                 }
774: 
775:                 if ($default === true && $claim('driver-default', $type, $id)) {
776:                     $driverDefaults[$type] = $name;
777:                 }
778:             }
779: 
780:             foreach ($declarations['spaceEntities'] ?? [] as [$entity, $suffix, $model]) {
781:                 if ($claim('space entity', (string) $entity, $id)) {
782:                     $spaceEntities[(string) $entity] = [(string) $suffix, $model];
783: 
784:                     $models[(string) $entity] = $model;
785:                 }
786:             }
787: 
788:             foreach ($declarations['models'] ?? [] as [$entity, $model]) {
789:                 if ($claim('model', (string) $entity, $id)) {
790:                     $models[(string) $entity] = $model;
791:                 }
792:             }
793: 
794:             foreach ($declarations['agents'] ?? [] as $definition) {
795:                 if ($definition instanceof AgentDefinition && $claim('agent', $definition->actorType, $id)) {
796:                     $agents[$definition->actorType] = $definition;
797:                 }
798:             }
799: 
800:             foreach ($declarations['nodes'] ?? [] as $definition) {
801:                 if ($definition instanceof NodeDefinition && $claim('node', $definition->slug, $id)) {
802:                     $nodes[$definition->slug] = $definition;
803:                     $nodeOwners[$definition->slug] = $id;
804:                 }
805:             }
806: 
807:             foreach ($declarations['eventFamilies'] ?? [] as $family) {
808:                 if ($family instanceof EventFamily && $claim('event family', $family->family, $id)) {
809:                     $eventFamilies[] = $family;
810:                 }
811:             }
812: 
813:             foreach ($declarations['telemetryLabels'] ?? [] as [$label, $values]) {
814:                 $telemetry[(string) $label] = array_values(array_unique([...($telemetry[(string) $label] ?? []), ...$values]));
815:             }
816:         }
817: 
818:         ksort($channelTypes, SORT_STRING);
819:         ksort($drivers, SORT_STRING);
820:         ksort($driverDefaults, SORT_STRING);
821:         ksort($telemetry, SORT_STRING);
822: 
823:         return new CompiledPluginGraph(
824:             key: $key,
825:             order: $order,
826:             packages: $packages,
827:             databases: $databases,
828:             disabled: $disabled,
829:             sections: $lists['sections'],
830:             schemaComponents: $schema,
831:             stages: $stages,
832:             stageOwners: $stageOwners,
833:             operations: $operations,
834:             operationOwners: $operationOwners,
835:             channelTypes: $channelTypes,
836:             spaces: $lists['spaces'],
837:             capabilities: $capabilities,
838:             drivers: $drivers,
839:             driverDefaults: $driverDefaults,
840:             routes: $lists['routes'],
841:             commands: $lists['commands'],
842:             rebuilders: $lists['rebuilders'],
843:             healthChecks: $lists['healthChecks'],
844:             pruners: $lists['pruners'],
845:             purgeMembers: $lists['purgeMembers'],
846:             outboxConsumers: $lists['outboxConsumers'],
847:             messageContributors: $lists['messageContributors'],
848:             spaceEntities: $spaceEntities,
849:             models: $models,
850:             eventFamilies: $eventFamilies,
851:             telemetryLabels: $telemetry,
852:             nodes: $nodes,
853:             nodeOwners: $nodeOwners,
854:             schemaOwners: $schemaOwners,
855:             agents: $agents,
856:         );
857:     }
858: }

### FINAL SOURCE packages/core/src/Telemetry/Enums/SignalName.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Telemetry\Enums;
6: 
7: use Chatom\Attributes\Spi;
8: 
9: /**
10:  * Closed signal catalog (D25 SIG-*). Metric labels are the allow list per case.
11:  *
12:  * @api
13:  */
14: #[Spi(kind: Spi::CALL, since: '1.0')]
15: enum SignalName: string
16: {
17:     case SendOutcome = 'SIG-SEND-OUTCOME';
18:     case OutboxAge = 'SIG-OUTBOX-AGE';
19:     case DeliveryOutcome = 'SIG-DELIVERY-ATTEMPT';
20:     case Dlq = 'SIG-DLQ';
21:     case ProjDrift = 'SIG-PROJ-DRIFT';
22:     case RecoveryFail = 'SIG-RECOVERY-FAIL';
23:     case Corr = 'SIG-CORR';
24:     case AgentsLoopStopped = 'agents.loop_stopped';
25:     case AfterCommitFail = 'SIG-AFTER-COMMIT-FAIL';
26: 
27:     public function unit(): string
28:     {
29:         return match ($this) {
30:             self::OutboxAge => 'seconds',
31:             self::Corr => 'n/a',
32:             default => 'count',
33:         };
34:     }
35: 
36:     /**
37:      * @return list<string>
38:      */
39:     public function allowedLabels(): array
40:     {
41:         return match ($this) {
42:             self::SendOutcome => ['operation', 'outcome'],
43:             self::OutboxAge => ['outcome'],
44:             self::DeliveryOutcome => ['outcome', 'failure_class'],
45:             self::Dlq => ['failure_class'],
46:             self::ProjDrift => ['projection'],
47:             self::RecoveryFail => ['outcome'],
48:             self::Corr, self::AgentsLoopStopped => [],
49:             self::AfterCommitFail => ['operation'],
50:         };
51:     }
52: 
53:     public function isMetric(): bool
54:     {
55:         return $this !== self::Corr;
56:     }
57: }

### FINAL SOURCE packages/testkit/src/Scenarios/AgentScenario.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Testkit\Scenarios;
6: 
7: use Chatom\Actors\Contracts\ActorDirectory;
8: use Chatom\Actors\Data\ActorRef;
9: use Chatom\Agents\Contracts\AgentHandler;
10: use Chatom\Agents\Contracts\AgentReply;
11: use Chatom\Agents\Contracts\AgentTrigger;
12: use Chatom\Agents\Internal\Jobs\RunAgentHandler;
13: use Chatom\Agents\Triggers\ChannelTypeTrigger;
14: use Chatom\Agents\Triggers\CommandTrigger;
15: use Chatom\Agents\Triggers\DirectChannelTrigger;
16: use Chatom\Agents\Triggers\MentionTrigger;
17: use Chatom\Channels\Data\ChannelId;
18: use Chatom\Channels\Models\Channel;
19: use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
20: use Chatom\Configuration\Internal\Settings\ActorSettings;
21: use Chatom\Configuration\Testing\ChatomConfig;
22: use Chatom\Members\Enums\MemberRole;
23: use Chatom\Members\Exceptions\NotAMemberException;
24: use Chatom\Members\Models\ChannelMember;
25: use Chatom\Messages\Contracts\Messages;
26: use Chatom\Messages\Data\SendMessage;
27: use Chatom\Messages\Models\Message;
28: use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
29: use Chatom\Telemetry\Contracts\SignalRecorder;
30: use Chatom\Telemetry\Enums\SignalName;
31: use Chatom\Testkit\PackageTestCase;
32: use Illuminate\Support\Facades\DB;
33: use Illuminate\Support\Facades\Queue;
34: use PHPUnit\Framework\Attributes\Test;
35: 
36: /** The consumer fixture supplies actual users and bots tables with overlapping ids. */
37: abstract class AgentScenario extends PackageTestCase
38: {
39:     /** @return array{ActorRef, ActorRef, ActorRef} human, first bot, second bot */
40:     abstract protected function createActors(): array;
41: 
42:     #[Test]
43:     public function typed_members_reply_once_and_retry_without_new_messages(): void
44:     {
45:         [$human, $first, $second] = $this->createActors();
46:         self::assertSame($human->id, $first->id);
47:         self::assertFalse($human->equals($first));
48:         $directory = $this->app->make(ActorDirectory::class);
49:         self::assertNotSame($directory->resolve($human)::class, $directory->resolve($first)::class);
50:         $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
51:         foreach ([$human, $first, $second] as $actor) {
52:             ChannelMember::query()->create([
53:                 'channel_id' => $channel->getKey(), 'user_type' => $actor->type, 'user_id' => $actor->id,
54:                 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
55:             ]);
56:         }
57:         $queue = $this->app->make('queue');
58:         Queue::fake();
59:         $body = '@'.$first.' @'.$second.' hello';
60:         $sent = $this->app->make(Messages::class)->send(SendMessage::text(ChannelId::from($channel->getKey()), $human, $body));
61:         Queue::assertPushed(RunAgentHandler::class, 2);
62:         $jobs = Queue::pushed(RunAgentHandler::class)->all();
63:         Queue::swap($queue);
64:         foreach ($jobs as $job) {
65:             $this->app->call([$job, 'handle']);
66:         }
67:         self::assertSame(3, Message::query()->count());
68:         $replies = Message::query()->where('sender_type', $first->type)->get();
69:         self::assertCount(2, $replies);
70:         foreach ($replies as $reply) {
71:             self::assertSame('echo: '.$body, $reply->getAttribute('body'));
72:         }
73:         foreach ($jobs as $job) {
74:             $this->app->call([$job, 'handle']);
75:         }
76:         self::assertSame(3, Message::query()->count());
77:         self::assertSame($sent->message->id->value, $jobs[0]->trigger->message->id->value);
78:     }
79: 
80:     /** @param list<ActorRef> $actors */
81:     protected function channel(array $actors, string $type = 'messaging'): ChannelId
82:     {
83:         $channel = Channel::query()->create(['type' => $type, 'created_by_type' => $actors[0]->type, 'created_by_id' => $actors[0]->id]);
84:         foreach ($actors as $actor) {
85:             ChannelMember::query()->create([
86:                 'channel_id' => $channel->getKey(), 'user_type' => $actor->type, 'user_id' => $actor->id,
87:                 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
88:             ]);
89:         }
90: 
91:         return ChannelId::from($channel->getKey());
92:     }
93: 
94:     #[Test]
95:     public function a_direct_channel_triggers_without_a_mention(): void
96:     {
97:         [$human, $bot] = $this->createActors();
98:         ChatomConfig::override(['chatom.channel_types.direct' => ['grants' => ['member' => ['send_message', 'edit_own_message']]]]);
99:         $this->app->bind(MentionTrigger::class, DirectChannelTrigger::class);
100:         $this->app->make(Messages::class)->send(SendMessage::text($this->channel([$human, $bot], 'direct'), $human, 'hello'));
101:         self::assertSame(2, Message::query()->count());
102:         self::assertSame('echo: hello', Message::query()->where('sender_type', 'bot')->firstOrFail()->getAttribute('body'));
103:     }
104: 
105:     #[Test]
106:     public function an_unmentioned_bot_stays_silent_and_typed_ids_do_not_prefix_match(): void
107:     {
108:         [$human, $bot] = $this->createActors();
109:         Queue::fake();
110:         $channel = $this->channel([$human, $bot]);
111:         foreach (['hello', '@user:1', '@bot:10', '@bot:1-other'] as $body) {
112:             $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, $body));
113:         }
114:         Queue::assertNotPushed(RunAgentHandler::class);
115:         self::assertSame(4, Message::query()->count());
116:     }
117: 
118:     #[Test]
119:     public function removing_membership_before_a_queued_reply_denies_the_send(): void
120:     {
121:         [$human, $bot] = $this->createActors();
122:         Queue::fake();
123:         $channel = $this->channel([$human, $bot]);
124:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
125:         $job = Queue::pushed(RunAgentHandler::class)->first();
126:         ChannelMember::query()->where('user_type', $bot->type)->where('user_id', $bot->id)->delete();
127: 
128:         try {
129:             $this->app->call([$job, 'handle']);
130:             self::fail('Removed agent must not send.');
131:         } catch (NotAMemberException) {
132:             self::assertSame(1, Message::query()->count());
133:         }
134:     }
135: 
136:     #[Test]
137:     public function a_rollback_does_not_enqueue_and_a_commit_does(): void
138:     {
139:         [$human, $bot] = $this->createActors();
140:         Queue::fake();
141:         $channel = $this->channel([$human, $bot]);
142:         DB::beginTransaction();
143:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
144:         Queue::assertNotPushed(RunAgentHandler::class);
145:         DB::rollBack();
146:         Queue::assertNotPushed(RunAgentHandler::class);
147:         self::assertSame(0, Message::query()->count());
148:         DB::beginTransaction();
149:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
150:         Queue::assertNotPushed(RunAgentHandler::class);
151:         DB::commit();
152:         Queue::assertPushed(RunAgentHandler::class, 1);
153:     }
154: 
155:     #[Test]
156:     public function a_progressive_reply_revises_its_draft_and_replays_the_send(): void
157:     {
158:         [$human, $bot] = $this->createActors();
159:         Queue::fake();
160:         $channel = $this->channel([$human, $bot]);
161:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
162:         $job = Queue::pushed(RunAgentHandler::class)->first();
163:         $definition = $this->app->make(RuntimeDefinitions::class)->plugins->agents[$bot->type];
164:         $this->app->bind($definition->handler, static fn (): AgentHandler => new class implements AgentHandler
165:         {
166:             public function key(): string
167:             {
168:                 return 'echo';
169:             }
170: 
171:             public function handle(AgentTrigger $trigger, AgentReply $reply): void
172:             {
173:                 $id = $reply->draft('thinking');
174:                 $reply->revise($id, 'finished');
175:                 $reply->send('second');
176:             }
177:         });
178:         $this->app->call([$job, 'handle']);
179:         $draft = Message::query()->where('body', 'finished')->firstOrFail();
180:         self::assertSame(2, (int) $draft->getAttribute('revision'));
181:         self::assertSame(1, $draft->getAttribute('extra_data')['chatom.agent.depth']);
182:         $this->app->call([$job, 'handle']);
183:         self::assertSame(3, Message::query()->count());
184:         self::assertSame(2, (int) $draft->fresh()->getAttribute('revision'));
185:     }
186: 
187:     #[Test]
188:     public function the_depth_limit_stops_a_job_and_records_a_metric(): void
189:     {
190:         [$human, $bot] = $this->createActors();
191:         Queue::fake();
192:         $channel = $this->channel([$human, $bot]);
193:         $message = $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot))->message;
194:         $recorder = new class implements SignalRecorder
195:         {
196:             public int $stopped = 0;
197: 
198:             public function count(SignalName $signal, int $value, array $labels = []): void
199:             {
200:                 if ($signal === SignalName::AgentsLoopStopped) {
201:                     $this->stopped += $value;
202:                 }
203:             }
204: 
205:             public function gauge(SignalName $signal, float $value, array $labels = []): void {}
206: 
207:             public function trace(string $name, array $fields = []): void {}
208:         };
209:         $this->app->instance(SignalRecorder::class, $recorder);
210:         $trigger = new AgentTrigger(Queue::pushed(RunAgentHandler::class)->first()->trigger->space, $channel, $message, $bot, 'messaging', 3);
211:         $this->app->call([new RunAgentHandler($trigger), 'handle']);
212:         self::assertSame(1, $recorder->stopped);
213:         self::assertSame(1, Message::query()->count());
214:     }
215: 
216:     #[Test]
217:     public function trigger_policies_match_exact_channel_types_and_command_boundaries(): void
218:     {
219:         [$human, $bot] = $this->createActors();
220:         Queue::fake();
221:         $channel = $this->channel([$human, $bot]);
222:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
223:         $trigger = Queue::pushed(RunAgentHandler::class)->first()->trigger;
224:         self::assertTrue((new ChannelTypeTrigger('messaging'))->shouldTrigger($trigger));
225:         self::assertFalse((new ChannelTypeTrigger('direct'))->shouldTrigger($trigger));
226:         foreach (['/echo' => true, '/echo hello' => true, '/echoes' => false, 'x /echo' => false] as $body => $expected) {
227:             $message = $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, $body))->message;
228:             self::assertSame($expected, (new CommandTrigger('/echo'))->shouldTrigger(new AgentTrigger($trigger->space, $channel, $message, $bot)));
229:         }
230:     }
231: 
232:     #[Test]
233:     public function definitions_require_an_agent_provider_and_survive_the_cache_round_trip(): void
234:     {
235:         $this->artisan('chatom:optimize')->assertExitCode(0);
236:         $graph = $this->app->make(RuntimeDefinitions::class)->plugins;
237:         self::assertArrayHasKey('bot', $graph->agents);
238:         $providers = $this->app->make(ActorSettings::class)->providers;
239: 
240:         try {
241:             ChatomConfig::override(['chatom.actors.providers' => []]);
242:             $this->app->make(RuntimeDefinitions::class);
243:             self::fail('An agent definition requires an agent provider.');
244:         } catch (InvalidPluginGraphException $exception) {
245:             self::assertStringContainsString('AGENT_ACTOR_PROVIDER bot', $exception->getMessage());
246:         } finally {
247:             ChatomConfig::override(['chatom.actors.providers' => $providers]);
248:         }
249:     }
250: 
251:     #[Test]
252:     public function queue_serialization_preserves_the_original_trigger_on_retry(): void
253:     {
254:         [$human, $bot] = $this->createActors();
255:         Queue::fake();
256:         $channel = $this->channel([$human, $bot]);
257:         $this->app->make(Messages::class)->send(SendMessage::text($channel, $human, '@'.$bot));
258:         $original = Queue::pushed(RunAgentHandler::class)->first();
259:         $restored = unserialize(serialize($original));
260:         self::assertSame($original->uniqueId(), $restored->uniqueId());
261:         self::assertTrue($restored->afterCommit);
262:         $this->app->call([$restored, 'handle']);
263:         $this->app->call([$restored, 'handle']);
264:         self::assertSame(2, Message::query()->count());
265:     }
266: }

### FINAL SOURCE examples/echo-bot/.gitignore
1: /vendor/
2: /composer.lock
3: /.phpunit.cache/

### FINAL SOURCE examples/echo-bot/README.md
1: # Echo bot
2: 
3: A standalone Composer path example using Chatom's public Agent SPI. `Bot` implements `Agent`; `BotActorProvider` resolves the typed `bot` identity from its own table. `EchoBotPlugin` owns only the `bots` schema and registers a mention-triggered `EchoHandler`. Its service provider registers the plugin before definitions compile.
4: 
5: The host adds `BotActorProvider` and its human provider to `chatom.actors.providers`, maps `chatom.table_names.bots` to `bots`, and adds bots as channel members. The example fixture creates `users.id=1` and `bots.id=1`; they resolve to different actor models. Two bots mentioned by a human each send one `echo: <text>` reply. Bot-origin echoes do not retrigger either bot. Reply retries replay persisted messages.
6: 
7: ```bash
8: COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
9: composer test
10: ```
11: 
12: The reusable `Chatom\Testkit\Scenarios\AgentScenario` also checks direct-channel policy, membership removal, rollback, draft/revise, depth limits, cache round trips, and queued trigger serialization. Tests use SQLite in memory. With an asynchronous queue connection, run a Laravel queue worker and use a shared cache for uniqueness.
13: 
14: See `docs/advanced/agents.md` in the monorepo for progressive replies, custom policies, origin allowlists, deterministic retry requirements and the commit-to-queue delivery gap.

### FINAL SOURCE examples/echo-bot/composer.json
1: {
2:     "name": "acme/chatom-echo-bot",
3:     "description": "Unpublished example of typed bot actors and queued Chatom Agent SPI.",
4:     "type": "library",
5:     "license": "MIT",
6:     "require": {
7:         "php": "^8.4",
8:         "axiomasoft/chatom": "^1.0@RC"
9:     },
10:     "require-dev": {
11:         "axiomasoft/chatom-testkit": "1.0.0-rc.1"
12:     },
13:     "autoload": {
14:         "psr-4": {
15:             "Acme\\EchoBot\\": "src/"
16:         }
17:     },
18:     "autoload-dev": {
19:         "psr-4": {
20:             "Acme\\EchoBot\\Tests\\": "tests/"
21:         }
22:     },
23:     "extra": {
24:         "laravel": {
25:             "providers": [
26:                 "Acme\\EchoBot\\EchoBotServiceProvider"
27:             ]
28:         }
29:     },
30:     "repositories": [
31:         {
32:             "type": "path",
33:             "url": "../../packages/*",
34:             "options": {
35:                 "versions": {
36:                     "axiomasoft/chatom": "1.0.0-rc.1",
37:                     "axiomasoft/chatom-testkit": "1.0.0-rc.1"
38:                 }
39:             }
40:         }
41:     ],
42:     "minimum-stability": "RC",
43:     "prefer-stable": true,
44:     "config": {
45:         "allow-plugins": {
46:             "pestphp/pest-plugin": true
47:         }
48:     },
49:     "scripts": {
50:         "test": "@php vendor/bin/pest"
51:     }
52: }

### FINAL SOURCE examples/echo-bot/phpunit.xml
1: <?xml version="1.0" encoding="UTF-8"?>
2: <phpunit bootstrap="vendor/autoload.php" colors="true" executionOrder="random"
3:          failOnWarning="true" failOnRisky="true" failOnEmptyTestSuite="true" cacheDirectory=".phpunit.cache">
4:     <testsuites><testsuite name="Contract"><directory>tests</directory></testsuite></testsuites>
5:     <php>
6:         <env name="APP_ENV" value="testing" force="true"/>
7:         <env name="DB_CONNECTION" value="sqlite" force="true"/>
8:         <env name="DB_DATABASE" value=":memory:" force="true"/>
9:         <env name="CHATOM_TEST_DESTRUCTIVE_OPT_IN" value="1" force="true"/>
10:         <env name="CACHE_STORE" value="array" force="true"/>
11:         <env name="SESSION_DRIVER" value="array" force="true"/>
12:     </php>
13: </phpunit>

### FINAL SOURCE examples/echo-bot/src/Bot.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot;
6: 
7: use Chatom\Agents\Contracts\Agent;
8: use Illuminate\Database\Eloquent\Model;
9: 
10: final class Bot extends Model implements Agent
11: {
12:     protected $table = 'bots';
13: 
14:     protected $guarded = [];
15: 
16:     public $timestamps = false;
17: 
18:     public function getChatomId(): string|int
19:     {
20:         return (string) $this->getKey();
21:     }
22: 
23:     public function getChatomName(): string
24:     {
25:         return (string) $this->getAttribute('name');
26:     }
27: 
28:     public function getChatomAvatar(): ?string
29:     {
30:         return null;
31:     }
32: 
33:     public function handlerKey(): string
34:     {
35:         return 'echo';
36:     }
37: }

### FINAL SOURCE examples/echo-bot/src/BotActorProvider.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Actors\Contracts\ActorProvider;
9: use Chatom\Actors\Enums\ActorKind;
10: use Illuminate\Http\Request;
11: 
12: final readonly class BotActorProvider implements ActorProvider
13: {
14:     public function type(): string
15:     {
16:         return 'bot';
17:     }
18: 
19:     public function kind(): ActorKind
20:     {
21:         return ActorKind::Agent;
22:     }
23: 
24:     public function resolveMany(array $ids): array
25:     {
26:         $actors = [];
27:         foreach (Bot::query()->whereKey($ids)->get() as $bot) {
28:             $actors[(string) $bot->getKey()] = $bot;
29:         }
30: 
31:         return $actors;
32:     }
33: 
34:     public function recognizes(Actor $actor): bool
35:     {
36:         return $actor instanceof Bot;
37:     }
38: 
39:     public function fromRequest(Request $request): ?Actor
40:     {
41:         return null;
42:     }
43: }

### FINAL SOURCE examples/echo-bot/src/EchoBotPlugin.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot;
6: 
7: use Acme\EchoBot\Schema\BotsSchema;
8: use Chatom\Agents\Data\AgentDefinition;
9: use Chatom\Agents\Triggers\MentionTrigger;
10: use Chatom\Plugins\Contracts\Plugin;
11: use Chatom\Plugins\PluginManifest;
12: use Chatom\Plugins\PluginRegistrar;
13: 
14: final class EchoBotPlugin implements Plugin
15: {
16:     public function manifest(): PluginManifest
17:     {
18:         return new PluginManifest('acme.echo-bot', 'acme/chatom-echo-bot');
19:     }
20: 
21:     public function register(PluginRegistrar $registrar): void
22:     {
23:         $registrar->schema(BotsSchema::class)->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class));
24:     }
25: }

### FINAL SOURCE examples/echo-bot/src/EchoBotServiceProvider.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot;
6: 
7: use Chatom\Plugins\Plugins;
8: use Illuminate\Support\ServiceProvider;
9: 
10: final class EchoBotServiceProvider extends ServiceProvider
11: {
12:     public function register(): void
13:     {
14:         Plugins::add($this->app, EchoBotPlugin::class);
15:     }
16: }

### FINAL SOURCE examples/echo-bot/src/EchoHandler.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot;
6: 
7: use Chatom\Agents\Contracts\AgentHandler;
8: use Chatom\Agents\Contracts\AgentReply;
9: use Chatom\Agents\Contracts\AgentTrigger;
10: 
11: final readonly class EchoHandler implements AgentHandler
12: {
13:     public function key(): string
14:     {
15:         return 'echo';
16:     }
17: 
18:     public function handle(AgentTrigger $trigger, AgentReply $reply): void
19:     {
20:         $reply->send('echo: '.$trigger->message->body);
21:     }
22: }

### FINAL SOURCE examples/echo-bot/src/Schema/BotsSchema.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Schema;
6: 
7: use Acme\EchoBot\Schema\Steps\V1_CreateBots;
8: use Chatom\Schema\Contracts\SchemaComponent;
9: use Chatom\Schema\Data\SchemaSpace;
10: 
11: final readonly class BotsSchema implements SchemaComponent
12: {
13:     public function id(): string
14:     {
15:         return 'acme_bots';
16:     }
17: 
18:     public function tables(): array
19:     {
20:         return ['bots'];
21:     }
22: 
23:     public function steps(): array
24:     {
25:         return ['2026_10_03_000001_create_bots' => V1_CreateBots::class];
26:     }
27: 
28:     public function dependsOn(): array
29:     {
30:         return [];
31:     }
32: 
33:     public function appliesTo(SchemaSpace $space): bool
34:     {
35:         return $space->id === 'default';
36:     }
37: }

### FINAL SOURCE examples/echo-bot/src/Schema/Steps/V1_CreateBots.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Schema\Steps;
6: 
7: use Chatom\Schema\Contracts\SchemaStep;
8: use Chatom\Schema\SpaceSchema;
9: use Illuminate\Database\Schema\Blueprint;
10: 
11: final readonly class V1_CreateBots implements SchemaStep
12: {
13:     public function up(SpaceSchema $schema): void
14:     {
15:         $schema->create('bots', static function (Blueprint $table): void {
16:             $table->unsignedBigInteger('id');
17:             $table->primary(['id']);
18:             $table->string('name');
19:         });
20:     }
21: 
22:     public function down(SpaceSchema $schema): void
23:     {
24:         $schema->drop('bots');
25:     }
26: }

### FINAL SOURCE examples/echo-bot/tests/EchoBotTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Tests;
6: 
7: use Acme\EchoBot\Tests\Support\EchoFixture;
8: use Chatom\Testkit\Scenarios\AgentScenario;
9: 
10: final class EchoBotTest extends AgentScenario
11: {
12:     use EchoFixture;
13: }

### FINAL SOURCE examples/echo-bot/tests/Pest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: // AgentScenario carries the reusable member behavior assertions.

### FINAL SOURCE examples/echo-bot/tests/Support/EchoFixture.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Tests\Support;
6: 
7: use Acme\EchoBot\Bot;
8: use Acme\EchoBot\BotActorProvider;
9: use Acme\EchoBot\EchoBotServiceProvider;
10: use Chatom\Actors\Data\ActorRef;
11: use Chatom\ChatomServiceProvider;
12: use Illuminate\Database\Schema\Blueprint;
13: use Illuminate\Support\Facades\Schema;
14: 
15: trait EchoFixture
16: {
17:     protected function chatomProviders(): array
18:     {
19:         return [ChatomServiceProvider::class, EchoBotServiceProvider::class];
20:     }
21: 
22:     protected function defineEnvironment($app): void
23:     {
24:         parent::defineEnvironment($app);
25:         $app['config']->set('chatom.table_names.bots', 'bots');
26:         $app['config']->set('chatom.actors.providers', [BotActorProvider::class, UserActorProvider::class]);
27:     }
28: 
29:     /** @return array{ActorRef, ActorRef, ActorRef} */
30:     protected function createActors(): array
31:     {
32:         Schema::create('users', static function (Blueprint $table): void {
33:             $table->unsignedBigInteger('id')->primary();
34:             $table->string('name');
35:         });
36:         User::query()->create(['id' => 1, 'name' => 'Human']);
37:         Bot::query()->create(['id' => 1, 'name' => 'Echo one']);
38:         Bot::query()->create(['id' => 2, 'name' => 'Echo two']);
39: 
40:         return [ActorRef::of('user', '1'), ActorRef::of('bot', '1'), ActorRef::of('bot', '2')];
41:     }
42: }

### FINAL SOURCE examples/echo-bot/tests/Support/User.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Tests\Support;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Illuminate\Database\Eloquent\Model;
9: 
10: final class User extends Model implements Actor
11: {
12:     protected $guarded = [];
13: 
14:     public $timestamps = false;
15: 
16:     public function getChatomId(): string|int
17:     {
18:         return (string) $this->getKey();
19:     }
20: 
21:     public function getChatomName(): string
22:     {
23:         return (string) $this->getAttribute('name');
24:     }
25: 
26:     public function getChatomAvatar(): ?string
27:     {
28:         return null;
29:     }
30: }

### FINAL SOURCE examples/echo-bot/tests/Support/UserActorProvider.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Tests\Support;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Actors\Contracts\ActorProvider;
9: use Chatom\Actors\Enums\ActorKind;
10: use Illuminate\Http\Request;
11: 
12: final readonly class UserActorProvider implements ActorProvider
13: {
14:     public function type(): string
15:     {
16:         return 'user';
17:     }
18: 
19:     public function kind(): ActorKind
20:     {
21:         return ActorKind::Human;
22:     }
23: 
24:     public function resolveMany(array $ids): array
25:     {
26:         $actors = [];
27:         foreach (User::query()->whereKey($ids)->get() as $bot) {
28:             $actors[(string) $bot->getKey()] = $bot;
29:         }
30: 
31:         return $actors;
32:     }
33: 
34:     public function recognizes(Actor $actor): bool
35:     {
36:         return $actor instanceof User;
37:     }
38: 
39:     public function fromRequest(Request $request): ?Actor
40:     {
41:         return null;
42:     }
43: }

### FINAL SOURCE tests/Feature/Agents/AgentCycleTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Tests\Feature\Agents;
6: 
7: use Acme\EchoBot\Tests\Support\AllowBotServiceProvider;
8: use Acme\EchoBot\Tests\Support\EchoFixture;
9: use Chatom\Channels\Data\ChannelId;
10: use Chatom\Channels\Models\Channel;
11: use Chatom\ChatomServiceProvider;
12: use Chatom\Members\Models\ChannelMember;
13: use Chatom\Messages\Contracts\Messages;
14: use Chatom\Messages\Data\SendMessage;
15: use Chatom\Messages\Models\Message;
16: use Chatom\Telemetry\Contracts\SignalRecorder;
17: use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
18: use Chatom\Testkit\PackageTestCase;
19: use PHPUnit\Framework\Attributes\Test;
20: 
21: require_once __DIR__.'/Support/AgentFixtures.php';
22: 
23: final class AgentCycleTest extends PackageTestCase
24: {
25:     use EchoFixture;
26: 
27:     protected function chatomProviders(): array
28:     {
29:         return [ChatomServiceProvider::class, AllowBotServiceProvider::class];
30:     }
31: 
32:     #[Test]
33:     public function an_explicit_origin_allowlist_still_stops_at_the_depth_bound(): void
34:     {
35:         [$human, $first, $second] = $this->createActors();
36:         $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
37:         foreach ([$human, $first, $second] as $actor) {
38:             ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'user_type' => $actor->type, 'user_id' => $actor->id, 'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
39:         }
40:         $recorder = new RecordingSignalRecorder;
41:         $this->app->instance(SignalRecorder::class, $recorder);
42:         $this->app->make(Messages::class)->send(SendMessage::text(ChannelId::from($channel->getKey()), $human, '@'.$first.' @'.$second));
43:         self::assertSame(7, Message::query()->count());
44:         self::assertSame(4, Message::query()->get()->filter(fn (Message $message): bool => ($message->getAttribute('extra_data')['chatom.agent.depth'] ?? null) === 2)->count());
45:         $stops = array_filter($recorder->events(), static fn (array $event): bool => ($event['signal'] ?? '') === 'agents.loop_stopped');
46:         self::assertCount(8, $stops);
47:     }
48: }

### FINAL SOURCE tests/Feature/Agents/AgentGraphTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: use Acme\EchoBot\EchoBotPlugin;
6: use Acme\EchoBot\EchoHandler;
7: use Acme\EchoBot\Tests\Support\InvalidAgentPlugin;
8: use Chatom\Agents\Contracts\AgentHandler;
9: use Chatom\Agents\Data\AgentDefinition;
10: use Chatom\Agents\Triggers\MentionTrigger;
11: use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
12: use Chatom\Plugins\Internal\PluginGraphCompiler;
13: 
14: require_once __DIR__.'/Support/AgentFixtures.php';
15: 
16: it('rejects duplicate actor types within and across agent plugins', function (): void {
17:     $definition = new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class);
18:     InvalidAgentPlugin::$definitions = [$definition, $definition];
19:     expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION agent bot');
20:     InvalidAgentPlugin::$definitions = [$definition];
21:     expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class, EchoBotPlugin::class]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION agent bot');
22: });
23: 
24: it('rejects malformed agent definitions and non-concrete handler classes', function (): void {
25:     foreach ([
26:         new AgentDefinition('bot', AgentHandler::class, MentionTrigger::class),
27:         new AgentDefinition('bot', stdClass::class, MentionTrigger::class),
28:         new AgentDefinition('bot', EchoHandler::class, stdClass::class),
29:         new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, maxDepth: 0),
30:         new AgentDefinition('Bot', EchoHandler::class, MentionTrigger::class),
31:     ] as $definition) {
32:         InvalidAgentPlugin::$definitions = [$definition];
33:         expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class]))->toThrow(InvalidPluginGraphException::class);
34:     }
35: });

### FINAL SOURCE tests/Feature/Agents/EchoBotScenarioTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Tests\Feature\Agents;
6: 
7: use Acme\EchoBot\Tests\Support\EchoFixture;
8: use Chatom\Testkit\Scenarios\AgentScenario;
9: 
10: final class EchoBotScenarioTest extends AgentScenario
11: {
12:     use EchoFixture;
13: }

### FINAL SOURCE tests/Feature/Agents/Support/AgentFixtures.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Acme\EchoBot\Tests\Support;
6: 
7: use Acme\EchoBot\EchoHandler;
8: use Acme\EchoBot\Schema\BotsSchema;
9: use Chatom\Agents\Data\AgentDefinition;
10: use Chatom\Agents\Triggers\MentionTrigger;
11: use Chatom\Plugins\Contracts\Plugin;
12: use Chatom\Plugins\PluginManifest;
13: use Chatom\Plugins\PluginRegistrar;
14: use Chatom\Plugins\Plugins;
15: use Illuminate\Support\ServiceProvider;
16: 
17: final class AllowBotPlugin implements Plugin
18: {
19:     public function manifest(): PluginManifest
20:     {
21:         return new PluginManifest('acme.allow-bot', 'acme/chatom-echo-bot');
22:     }
23: 
24:     public function register(PluginRegistrar $registrar): void
25:     {
26:         $registrar->schema(BotsSchema::class)->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, 2, ['bot']));
27:     }
28: }
29: 
30: final class AllowBotServiceProvider extends ServiceProvider
31: {
32:     public function register(): void
33:     {
34:         Plugins::add($this->app, AllowBotPlugin::class);
35:     }
36: }
37: 
38: final class InvalidAgentPlugin implements Plugin
39: {
40:     /** @var list<AgentDefinition> */
41:     public static array $definitions = [];
42: 
43:     public function manifest(): PluginManifest
44:     {
45:         return new PluginManifest('acme.invalid-agent', 'acme/chatom-echo-bot');
46:     }
47: 
48:     public function register(PluginRegistrar $registrar): void
49:     {
50:         foreach (self::$definitions as $definition) {
51:             $registrar->agent($definition);
52:         }
53:     }
54: }

### FINAL SOURCE tests/Integration/Pipelines/SendPipelineGraphTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: use Illuminate\Support\Facades\Artisan;
6: 
7: it('prints the approved send graph with all companion contributions', function (): void {
8:     expect(Artisan::call('chatom:pipelines', ['operation' => 'message.send']))->toBe(0);
9:     $output = Artisan::output();
10:     $golden = __DIR__.'/message.send.txt';
11: 
12:     if (getenv('UPDATE_PIPELINE_GOLDEN') === '1') {
13:         file_put_contents($golden, $output);
14:     }
15: 
16:     expect($output)->toBe(file_get_contents($golden));
17:     $ids = array_map(static fn (string $line): string => preg_split('/\s+/', trim($line))[2], array_filter(explode("\n", trim($output))));
18:     expect($ids)->toBe([
19:         'core.resolve-document', 'core.authorize-sender', 'core.validate-content', 'core.validate-length',
20:         'core.parse-mentions', 'attachments.validate', 'core.content-filters', 'forum.content-limits',
21:         'core.rate-limit', 'core.lock-channel', 'core.reauthorize-sender', 'core.persist-message',
22:         'core.persist-mentions', 'attachments.persist', 'core.attach-nodes', 'core.record-outbox',
23:         'broadcasting.publish-message-created', 'core.notify-offline', 'forum.mark-rerank',
24:         'forum.project-search', 'core.dispatch-events', 'agents.trigger',
25:     ]);
26: });

### FINAL SOURCE tests/Integration/Pipelines/message.send.txt
1: message.send  prepare  core.resolve-document  Chatom\Messages\Internal\Pipeline\ResolveDocument
2: message.send  authorize  core.authorize-sender  Chatom\Messages\Internal\Pipeline\AuthorizeSender
3: message.send  validate  core.validate-content  Chatom\Messages\Internal\Pipeline\ValidateContent
4: message.send  validate  core.validate-length  Chatom\Messages\Internal\Pipeline\ValidateLength
5: message.send  validate  core.parse-mentions  Chatom\Messages\Internal\Pipeline\ParseMentions
6: message.send  validate  attachments.validate  Chatom\Attachments\Internal\Pipeline\ValidateAttachments
7: message.send  validate  core.content-filters  Chatom\Messages\Internal\Pipeline\ApplyContentFilters
8: message.send  validate  forum.content-limits  Chatom\Forum\Internal\Pipeline\ContentLimitsStage  [channel_types=forum_topic]
9: message.send  validate  core.rate-limit  Chatom\Messages\Internal\Pipeline\EnforceRateLimit
10: message.send  lock  core.lock-channel  Chatom\Messages\Internal\Pipeline\LockChannel
11: message.send  reauthorize  core.reauthorize-sender  Chatom\Messages\Internal\Pipeline\AuthorizeSender
12: message.send  persist  core.persist-message  Chatom\Messages\Internal\Pipeline\PersistMessage
13: message.send  project  core.persist-mentions  Chatom\Messages\Internal\Pipeline\PersistMentions
14: message.send  project  attachments.persist  Chatom\Attachments\Internal\Pipeline\PersistAttachments  [requires=attachments]
15: message.send  project  core.attach-nodes  Chatom\Messages\Internal\Pipeline\AttachNodes
16: message.send  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
17: message.send  after_commit  broadcasting.publish-message-created  Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated
18: message.send  after_commit  core.notify-offline  Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers
19: message.send  after_commit  forum.mark-rerank  Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank  [channel_types=forum_topic]
20: message.send  after_commit  forum.project-search  Chatom\Forum\Internal\Pipeline\ProjectSearchDocument  [channel_types=forum_topic]
21: message.send  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
22: message.send  after_commit  agents.trigger  Chatom\Agents\Internal\Pipeline\TriggerAgents

### FINAL SOURCE docs/advanced/agents.md
1: ---
2: title: Building a bot
3: description: Register typed bot actors, trigger queued handlers, and send progressive replies through Chatom.
4: ---
5: 
6: # Building a bot
7: 
8: A bot is an actor identified by `ActorRef::of('bot', '1')`. It may live in a table separate from users: `user:1` and `bot:1` are different actors. Implement `Agent` on the bot model and register an `ActorProvider` whose `type()` is `bot` and whose `kind()` is `ActorKind::Agent`. Add that provider to `chatom.actors.providers` alongside your human provider. The server derives operation origin from this provider; there is no origin argument on `SendMessage`.
9: 
10: Declare the bot behavior in a plugin:
11: 
12: ```php
13: use Chatom\Agents\Data\AgentDefinition;
14: use Chatom\Agents\Triggers\MentionTrigger;
15: use Chatom\Plugins\PluginRegistrar;
16: 
17: public function register(PluginRegistrar $registrar): void
18: {
19:     $registrar->agent(new AgentDefinition(
20:         actorType: 'bot',
21:         handler: EchoHandler::class,
22:         trigger: MentionTrigger::class,
23:         maxDepth: 3,
24:     ));
25: }
26: ```
27: 
28: The definitions compiler rejects duplicate agent actor types, absent or human actor providers, invalid handler or trigger classes, and invalid depth limits. Handlers and policies belong to your plugin namespace or are core SPI classes. Both are resolved from the Laravel container, so constructors may use application services. The actor's `handlerKey()` must match the registered handler's `key()`.
29: 
30: ## Triggers and queued work
31: 
32: After a successful `message.send`, the `agents.trigger` stage runs after `core.dispatch-events` and after the transaction commits. It checks active channel members against registered agent definitions and queues `RunAgentHandler`. Rolling back the send does not enqueue a handler. A unique job key includes space, typed agent identity and triggering message id; the queue uniqueness lock expires after one hour. Use a shared cache for uniqueness across workers and run your Laravel queue worker for an asynchronous queue connection.
33: 
34: The built-in policies are:
35: 
36: | Policy | Rule |
37: | --- | --- |
38: | `MentionTrigger` | A typed text mention such as `@bot:1`, with an exact id boundary |
39: | `DirectChannelTrigger` | Channel type is `direct` |
40: | `ChannelTypeTrigger` | Channel type matches the configured constructor argument |
41: | `CommandTrigger` | The body starts with the configured command, followed by whitespace or end of text |
42: 
43: Bind constructor arguments for `ChannelTypeTrigger` and `CommandTrigger` in your service provider, or implement `TriggerPolicy` to combine rules. The policy receives `AgentTrigger` with space, channel, immutable incoming message, typed agent identity, channel type and depth. Human `userId` document mentions retain their current meaning; bot mentions use explicit typed text. Client/wire changes are separate from this SPI.
44: 
45: ## Replies and progressive output
46: 
47: ```php
48: use Chatom\Agents\Contracts\AgentHandler;
49: use Chatom\Agents\Contracts\AgentReply;
50: use Chatom\Agents\Contracts\AgentTrigger;
51: 
52: final readonly class EchoHandler implements AgentHandler
53: {
54:     public function key(): string { return 'echo'; }
55: 
56:     public function handle(AgentTrigger $trigger, AgentReply $reply): void
57:     {
58:         $draft = $reply->draft('Thinking…');
59:         $reply->revise($draft, 'echo: '.$trigger->message->body);
60:     }
61: }
62: ```
63: 
64: `send()` and `draft()` return a `MessageId`. A draft is an ordinary message; `revise()` edits it through `Messages::edit`, reads the current revision and submits the expected revision for optimistic concurrency. An unchanged revision body is a no-op. The reply port permits revisions only of messages returned by its own sends; `edit()` remains an alias for existing handlers.
65: 
66: All sends use `Messages::send`: membership, channel permissions, filters, pipeline stages, events and receipts apply. Removing the bot's membership before the queued send produces `NotAMemberException`. No handler should write message rows directly.
67: 
68: Reply sends use deterministic receipt keys `agent:<actorType>:<agentId>:<triggerMessageId>`, with `:<n>` for subsequent sends. Long keys use `agent:` plus a SHA-256 digest to fit the API limit. Job retries reuse the original trigger snapshot and sequence. Repeating the same handler output replays existing messages; a different body under the same key is a receipt conflict. Keep output and send order deterministic across retries. Revisions and external handler side effects have no separate durable inbox or execution receipt. A handler that performs several changing revisions must itself account for retries.
69: 
70: ## Loop limits and delivery limits
71: 
72: Agent-origin messages are ignored by default, even when they mention another bot. To permit selected agent types, set `allowedAgentOrigins: ['assistant']` on the receiving definition. These types must have registered agent providers. Depth starts at zero for human messages; every reply stores the next depth in `extra_data['chatom.agent.depth']`. A response exceeding `maxDepth` is stopped and increments `agents.loop_stopped`. An operation-local `AgentDepth` fact accompanies trigger dispatch. Never accept a human-supplied origin as authority.
73: 
74: An after-commit queue dispatch is not a durable inbox: a process crash between commit and dispatch can lose the trigger. Queue retries and unique jobs reduce duplicate execution, while send receipts prevent duplicate persisted replies. They do not promise exactly-once execution, automatic recovery of a lost trigger, or idempotency for HTTP calls made by a handler. There is no native streaming protocol here; the progressive reply port supports a separate integration. Core has no LLM or HTTP client dependency.
75: 
76: ## Runnable echo-bot example
77: 
78: `examples/echo-bot` includes a `bots` schema component, bot model and provider, mention-based echo handler, and a host fixture backed by `users`. Its `AgentScenario` suite demonstrates overlapping ids, two bots without a loop, retry receipts, commit/rollback, membership denial, draft revisions and trigger policies.
79: 
80: From the repository:
81: 
82: ```bash
83: cd examples/echo-bot
84: COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
85: composer test
86: ```
87: 
88: The fixture maps the component's logical `bots` table to the physical `bots` table using `chatom.table_names.bots`. By default the schema prefix produces `chatom_bots`; align your bot model and host table mapping when using the component. The host owns authentication and its users table.

### FINAL SOURCE AGENTS.md
1: <!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->
2: 
3: # Chatom
4: 
5: - Edit this context only in `.ai/guidelines/agent-entrypoint.md`, then run
6:   `bash scripts/build-agent-docs.sh`.
7: - This is a Laravel package monorepo with TypeScript clients. Keep the PHP core
8:   transport-agnostic and preserve the boundaries in `docs/architecture/`.
9: - Put PHP package code under `packages/<name>/`, PHP tests under the existing
10:   `tests/` suites or package-owned `packages/<name>/tests/`; keep TypeScript clients
11:   under `packages/<name>/js` and applications under `apps/`.
12: - Treat public contracts, wire formats, migrations, package dependencies, and
13:   exported client APIs as SemVer surfaces.
14: - Keep dependencies pointing toward the core. Feature packages may use only its
15:   public contracts and declared extension points; packages do not write to tables
16:   owned by another package.
17: - For plan work, start at `plans/ACTIVE.md`; otherwise open only the documents
18:   needed for the task.
19: - Preserve unrelated worktree changes. Validate the affected scope with the
20:   relevant Composer checks (`lint:check`, `analyse`, `refactor:check`, `test`)
21:   and client package checks where applicable.
22: - For large tasks, prioritize implementation with lightweight affected checks.
23:   Defer independent review to a separate owner-requested session; do not add
24:   SKM review loops or repeat successful checks solely for workflow ceremony.
25:   Expand validation only for a concrete risk or failure. The owner's instruction
26:   takes precedence over skill and plan review defaults.

### FINAL SOURCE packages/core/src/Operations/Pipeline/OperationContext.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Operations\Pipeline;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Actors\Enums\ActorKind;
9: use Chatom\Attributes\Spi;
10: use Chatom\Operations\Exceptions\PipelineViolationException;
11: use Chatom\Spaces\Data\SpaceId;
12: 
13: /**
14:  * What a stage sees of one running operation: fixed facts (operation, space, connection, actor) plus a
15:  * typed blackboard keyed by class name. Nothing here is bound in the container, so nested operations never
16:  * share a context. The target — space and connection — cannot change after the operation starts.
17:  */
18: #[Spi(kind: Spi::CALL, since: '1.0')]
19: interface OperationContext
20: {
21:     /** Operation id, e.g. "message.send". */
22:     public function operation(): string;
23: 
24:     /** Unique id of this run (correlation id in telemetry). */
25:     public function operationId(): string;
26: 
27:     public function space(): SpaceId;
28: 
29:     /** Database connection name of the space; every Db effect goes through it. */
30:     public function connection(): string;
31: 
32:     public function actor(): ActorRef;
33: 
34:     /** Kind of the acting actor; the operation's origin (human or agent). */
35:     public function origin(): ActorKind;
36: 
37:     /** Channel type the operation targets, when it targets a channel. */
38:     public function channelType(): ?string;
39: 
40:     public function phase(): Phase;
41: 
42:     /** The command as normalized so far. */
43:     public function command(): object;
44: 
45:     /**
46:      * Replace the command with a normalized copy of the same class. Allowed in Prepare and Validate only.
47:      *
48:      * @throws PipelineViolationException
49:      */
50:     public function replaceCommand(object $command): void;
51: 
52:     /**
53:      * Put a fact on the blackboard under its class name. A fact is written once; overwriting one is a
54:      * pipeline violation, so two stages can never race for the same key.
55:      *
56:      * @throws PipelineViolationException
57:      */
58:     public function put(object $fact): void;
59: 
60:     /**
61:      * @template T of object
62:      *
63:      * @param  class-string<T>  $fact
64:      * @return T
65:      *
66:      * @throws PipelineViolationException when the fact is absent
67:      */
68:     public function get(string $fact): object;
69: 
70:     /** @param  class-string  $fact */
71:     public function has(string $fact): bool;
72: 
73:     /**
74:      * Declare that the persisted transition changed nothing (idempotent no-op): Project, Record and
75:      * AfterCommit are skipped. Allowed in Persist only.
76:      *
77:      * @throws PipelineViolationException
78:      */
79:     public function markUnchanged(): void;
80: 
81:     public function changed(): bool;
82: }

### FINAL SOURCE packages/core/src/Messages/Contracts/Messages.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Contracts;
6: 
7: use Chatom\Attributes\Api;
8: use Chatom\Messages\Data\DeleteMessage;
9: use Chatom\Messages\Data\EditMessage;
10: use Chatom\Messages\Data\FindMessage;
11: use Chatom\Messages\Data\FindMessages;
12: use Chatom\Messages\Data\MessageHistory;
13: use Chatom\Messages\Data\MessageView;
14: use Chatom\Messages\Data\SendMessage;
15: use Chatom\Messages\Data\SendMessageResult;
16: use Chatom\Support\Data\Page;
17: 
18: #[Api(since: '1.0')]
19: interface Messages
20: {
21:     public function send(SendMessage $command): SendMessageResult;
22: 
23:     public function edit(EditMessage $command): MessageView;
24: 
25:     public function delete(DeleteMessage $command): void;
26: 
27:     public function find(FindMessage $query): MessageView;
28: 
29:     /** @return list<MessageView> */
30:     public function findMany(FindMessages $query): array;
31: 
32:     /** @return Page<MessageView> */
33:     public function history(MessageHistory $query): Page;
34: }

### FINAL SOURCE packages/core/src/Messages/Internal/Pipeline/AuthorizeSender.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Pipeline;
6: 
7: use Chatom\Actors\Contracts\ActorDirectory;
8: use Chatom\Authorization\Internal\SenderAuthorization;
9: use Chatom\Channels\Enums\ChannelAction;
10: use Chatom\Channels\Internal\Contracts\ChannelRepository;
11: use Chatom\Channels\Models\Channel;
12: use Chatom\Members\Exceptions\NotAMemberException;
13: use Chatom\Members\Models\ChannelMember;
14: use Chatom\Messages\Exceptions\MessageRejectedException;
15: use Chatom\Messages\Internal\Data\SendMessageInput;
16: use Chatom\Operations\Pipeline\OperationContext;
17: use Chatom\Operations\Pipeline\Stage;
18: 
19: final readonly class AuthorizeSender implements Stage
20: {
21:     public function __construct(
22:         private ChannelRepository $channels,
23:         private SenderAuthorization $authorization,
24:     ) {}
25: 
26:     public function handle(OperationContext $context): void
27:     {
28:         $data = $context->command();
29:         assert($data instanceof SendMessageInput);
30:         $member = $this->authorization->memberOf(
31:             channelId: $data->channelId,
32:             userId: app(ActorDirectory::class)->refOf($data->sender),
33:             space: $data->space,
34:         );
35: 
36:         if (! $member instanceof ChannelMember) {
37:             throw NotAMemberException::forMessage(
38:                 "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
39:             );
40:         }
41: 
42:         $channel = $this->channels->find(id: $data->channelId, space: $data->space);
43:         $channelType = $channel instanceof Channel ? $channel->type : 'messaging';
44: 
45:         if ($this->authorization->isMuted($member)) {
46:             throw new MessageRejectedException(reason: 'muted');
47:         }
48: 
49:         if (! $this->authorization->allows(member: $member, action: ChannelAction::SendMessage, channelType: $channelType)) {
50:             throw new MessageRejectedException(reason: 'not_allowed');
51:         }
52: 
53:     }
54: }

### FINAL SOURCE packages/core/src/Messages/Internal/Pipeline/SendMessageReceipts.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Pipeline;
6: 
7: use Chatom\Actors\Contracts\ActorDirectory;
8: use Chatom\Messages\Internal\Contracts\MessageRepository;
9: use Chatom\Messages\Internal\Data\SendMessageInput;
10: use Chatom\Messages\Pipeline\SentMessage;
11: use Chatom\Operations\Enums\ReceiptCode;
12: use Chatom\Operations\Exceptions\ReceiptIntentException;
13: use Chatom\Operations\Internal\Data\ReceiptCompletion;
14: use Chatom\Operations\Internal\Data\ReceiptIntent;
15: use Chatom\Operations\Internal\Data\ReceiptResult;
16: use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
17: use Chatom\Operations\Internal\Services\MessageReplayGuard;
18: use Chatom\Operations\Internal\Services\MessageSendFingerprint;
19: use Chatom\Operations\Pipeline\OperationContext;
20: use Chatom\Spaces\Contracts\SpaceDefinitions;
21: 
22: final readonly class SendMessageReceipts implements ReceiptStrategy
23: {
24:     public function __construct(
25:         private MessageRepository $messages,
26:         private MessageReplayGuard $replays,
27:         private SpaceDefinitions $spaces,
28:     ) {}
29: 
30:     public function intent(OperationContext $context): ?ReceiptIntent
31:     {
32:         $data = $context->command();
33:         assert($data instanceof SendMessageInput);
34:         $clientKey = $data->clientMessageId;
35: 
36:         if ($clientKey === null || $clientKey === '') {
37:             return null;
38:         }
39: 
40:         $actor = app(ActorDirectory::class)->refOf($data->sender);
41: 
42:         return new ReceiptIntent(
43:             actor: $actor,
44:             operation: 'message.send',
45:             targetKey: 'channel:'.$data->channelId,
46:             clientKey: $clientKey,
47:             fingerprint: MessageSendFingerprint::version1($data, $context->space()->value),
48:         );
49:     }
50: 
51:     public function completion(OperationContext $context): ReceiptCompletion
52:     {
53:         $id = (string) $context->get(SentMessage::class)->message->getKey();
54: 
55:         return new ReceiptCompletion(
56:             outcome: ReceiptCode::Created,
57:             resourceType: 'message',
58:             resourceId: $id,
59:             deliveryIntentId: 'message.created:'.$id,
60:         );
61:     }
62: 
63:     public function replay(OperationContext $context, ReceiptResult $result): void
64:     {
65:         $data = $context->command();
66:         assert($data instanceof SendMessageInput);
67:         $receipt = $result->receipt ?? throw ReceiptIntentException::forMessage('Committed send receipt has no message.');
68:         $space = $this->spaces->get($context->space());
69:         $resourceId = $receipt->resource_id;
70:         $message = is_string($resourceId) && $resourceId !== ''
71:             ? $this->messages->findWithTrashed(id: $resourceId, space: $space->getId())
72:             : null;
73: 
74:         $context->put(new SentMessage($this->replays->message(
75:             space: $space,
76:             actor: $data->sender,
77:             channelId: $data->channelId,
78:             message: $message,
79:             receipt: $receipt,
80:         )));
81:     }
82: }

### FINAL SOURCE packages/core/src/Operations/Internal/Services/MessageReplayGuard.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Operations\Internal\Services;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Actors\Contracts\ActorDirectory;
9: use Chatom\Authorization\Internal\SenderAuthorization;
10: use Chatom\Members\Exceptions\NotAMemberException;
11: use Chatom\Members\Models\ChannelMember;
12: use Chatom\Messages\Exceptions\MessageNotFoundException;
13: use Chatom\Messages\Models\Message;
14: use Chatom\Operations\Internal\Models\IdempotencyReceipt;
15: use Chatom\Spaces\Space;
16: 
17: /**
18:  * Current visibility for a committed message.send replay (D09).
19:  *
20:  * Membership is checked before the resource is described, so a removed member
21:  * learns the same denial as a fresh send. A purged receipt is not_found and
22:  * does not free the key. A soft-deleted row is a content-free frame. This
23:  * method does not write.
24:  */
25: final readonly class MessageReplayGuard
26: {
27:     public function __construct(
28:         private SenderAuthorization $authorization,
29:     ) {}
30: 
31:     public function message(
32:         Space $space,
33:         Actor $actor,
34:         string $channelId,
35:         ?Message $message,
36:         IdempotencyReceipt $receipt,
37:     ): Message {
38:         $member = $this->authorization->memberOf(
39:             channelId: $channelId,
40:             userId: app(ActorDirectory::class)->refOf($actor),
41:             space: $space->getId(),
42:         );
43: 
44:         if (! $member instanceof ChannelMember) {
45:             throw NotAMemberException::forMessage(
46:                 "Sender [{$actor->getChatomId()}] is not a member of channel [{$channelId}].",
47:             );
48:         }
49: 
50:         if (! $message instanceof Message || $receipt->retention === 'resource_purged') {
51:             throw MessageNotFoundException::forMessage('Message is not available.');
52:         }
53: 
54:         if ((string) $message->getAttribute('channel_id') !== $channelId) {
55:             throw MessageNotFoundException::forMessage('Message is not available.');
56:         }
57: 
58:         if ($message->trashed()) {
59:             return $this->withoutContent($message);
60:         }
61: 
62:         return $message;
63:     }
64: 
65:     private function withoutContent(Message $message): Message
66:     {
67:         $copy = $message->replicate();
68:         $copy->setAttribute($message->getKeyName(), $message->getKey());
69:         $copy->setAttribute('body', null);
70:         $copy->setAttribute('content', null);
71:         $copy->setAttribute('extra_data', null);
72:         $copy->setAttribute('reaction_summary', null);
73:         $copy->exists = true;
74:         $copy->syncOriginal();
75: 
76:         return $copy;
77:     }
78: }

### FINAL SOURCE packages/core/src/Messages/Internal/Services/MessageService.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Services;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Channels\Internal\Contracts\ChannelRepository;
9: use Chatom\Channels\Models\Channel;
10: use Chatom\Configuration\Data\PaginationLimits;
11: use Chatom\Messages\Enums\DeleteScope;
12: use Chatom\Messages\Exceptions\MessageRejectedException;
13: use Chatom\Messages\Exceptions\MessageTransitionException;
14: use Chatom\Messages\Internal\Contracts\MessageRepository;
15: use Chatom\Messages\Internal\Data\DeleteMessageInput;
16: use Chatom\Messages\Internal\Data\EditMessageInput;
17: use Chatom\Messages\Internal\Data\SendMessageInput;
18: use Chatom\Messages\Internal\Enums\MessageTransitionCode;
19: use Chatom\Messages\Models\Message;
20: use Chatom\Messages\Pipeline\SentMessage;
21: use Chatom\Operations\Exceptions\ReceiptConflictException;
22: use Chatom\Operations\Internal\Data\MessageSendResult;
23: use Chatom\Operations\Internal\Data\MessageTransitionResult;
24: use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
25: use Chatom\Operations\Internal\Pipeline\OperationRunner;
26: use Chatom\Operations\Internal\Pipeline\OperationStarts;
27: use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
28: use Chatom\Operations\Internal\Services\ReceiptRetention;
29: use Chatom\Plugins\Internal\PluginContributions;
30: use Chatom\Spaces\Contracts\SpaceTransactions;
31: use Chatom\Spaces\Internal\SpaceRegistry;
32: use Chatom\Spaces\Space;
33: use Chatom\Telemetry\Signals;
34: use Illuminate\Contracts\Pagination\CursorPaginator;
35: use Throwable;
36: 
37: /** Runs message commands and returns their domain results. */
38: final readonly class MessageService
39: {
40:     public function __construct(
41:         private SpaceTransactions $transactions,
42:         private PaginationLimits $pagination,
43:         private OperationRunner $runner,
44:         private OperationStarts $starts,
45:         private ChannelRepository $channels,
46:         private MessageRepository $messages,
47:         private SpaceRegistry $spaces,
48:         private ReceiptRetention $retention,
49:         private Signals $signals,
50:     ) {}
51: 
52:     public function send(SendMessageInput $data): Message
53:     {
54:         return $this->sendWithReceipt($data)->message;
55:     }
56: 
57:     public function sendWithReceipt(SendMessageInput $data): MessageSendResult
58:     {
59:         try {
60:             $operation = $this->runner->run($this->starts->for(
61:                 operation: 'message.send',
62:                 space: $this->spaces->get($data->space ?? 'default'),
63:                 actor: $data->sender,
64:                 command: $data,
65:                 channelType: $this->channels->find(id: $data->channelId, space: $data->space)?->type,
66:             ));
67:         } catch (ReceiptConflictException $exception) {
68:             $this->signals->sendOutcome(operation: 'message.send', outcome: 'conflict');
69: 
70:             throw $exception;
71:         } catch (Throwable $exception) {
72:             $this->signals->sendOutcome(operation: 'message.send', outcome: 'rejected');
73: 
74:             throw $exception;
75:         }
76: 
77:         $verdict = $operation->get(ReceiptVerdict::class);
78:         $this->signals->sendOutcome(operation: 'message.send', outcome: $verdict->code->value);
79:         $normalized = $operation->command();
80:         assert($normalized instanceof SendMessageInput);
81: 
82:         return new MessageSendResult(
83:             message: $operation->get(SentMessage::class)->message,
84:             code: $verdict->code,
85:             data: $normalized,
86:         );
87:     }
88: 
89:     /**
90:      * Edit a message: re-validate the canonical `content` document and re-derive
91:      * the plaintext `body` through the SAME DocumentValidator + PlainTextRenderer
92:      * the send path uses, then update BOTH `content` and `body` (and optionally
93:      * extra data) atomically — so the canonical doc never desyncs from the derived
94:      * plaintext that search/notifications read. A plain-string edit is wrapped into
95:      * a single-paragraph document by EditMessageRequest (back-compat). Stamps
96:      * edited_at and fires MessageEdited.
97:      *
98:      * The same size/node bounds the send path applies (FIX 2) hold here, because
99:      * the reused DocumentValidator enforces them inside validate().
100:      *
101:      * Extension child rows are RECONCILED to the edited document inside the same
102:      * transaction (review finding #3): new stateful instanceIds get a child row,
103:      * existing ones are refreshed, and a row whose instanceId no longer appears in
104:      * the document is DELETED — so an edit that removes an extension cleans up its
105:      * row. The per-node write reuses the SAME ExtensionChildWriter the send Project stage
106:      * (AttachNodes) drives, never a duplicate.
107:      *
108:      * TODO(realtime-slice): the message.updated broadcast still carries only the
109:      * derived `body`; add the `content` document to the payload there (DEFER #4 —
110:      * belongs to the realtime/render slice, not this content boundary).
111:      *
112:      * @throws MessageRejectedException
113:      */
114:     public function edit(Message $message, EditMessageInput $data, Actor $actor): Message
115:     {
116:         $space = $this->spaces->get($this->spaceOf($message));
117:         $operation = $this->runner->run($this->starts->for(
118:             operation: 'message.edit', space: $space, actor: $actor,
119:             command: $data->forOperation($message, $actor, $space->getId()),
120:             channelType: $this->channels->find(id: (string) $message->getAttribute('channel_id'), space: $space->getId())?->type,
121:         ));
122:         $result = $operation->get(TransitionOutcome::class)->result;
123:         assert($result instanceof MessageTransitionResult);
124: 
125:         return $this->finishMessageMutation(message: $message, result: $result);
126:     }
127: 
128:     /**
129:      * Soft-delete a message at the given scope (self-only vs everyone) and fire
130:      * MessageDeleted carrying the actor and scope so listeners fan out correctly.
131:      */
132:     public function delete(Message $message, Actor $actor, DeleteScope $scope, int $expectedRevision): void
133:     {
134:         $space = $this->spaces->get($this->spaceOf($message));
135:         $operation = $this->runner->run($this->starts->for(
136:             operation: 'message.delete', space: $space, actor: $actor,
137:             command: new DeleteMessageInput(messageId: (string) $message->getKey(), channelId: (string) $message->getAttribute('channel_id'), space: $space->getId(), actor: $actor, scope: $scope, expectedRevision: $expectedRevision),
138:             channelType: $this->channels->find(id: (string) $message->getAttribute('channel_id'), space: $space->getId())?->type,
139:         ));
140:         $result = $operation->get(TransitionOutcome::class)->result;
141:         assert($result instanceof MessageTransitionResult);
142:         $deleted = $this->finishMessageMutation($message, $result);
143:         $message->setRawAttributes($deleted->getAttributes(), true);
144:     }
145: 
146:     /**
147:      * Remove the message row. The receipt stays so the same key cannot create
148:      * another message. Replay is not_found (D09); the body is not returned.
149:      */
150:     public function purge(Message $message): void
151:     {
152:         $space = $this->spaces->get($this->spaceOf($message));
153: 
154:         $messageId = (string) $message->getKey();
155: 
156:         $this->transactions->run($space->spaceId(), function () use ($message, $space, $messageId): void {
157:             $members = app(PluginContributions::class)->purgeMembers();
158: 
159:             // Every member vetoes before any member removes irreversible data (stored blobs).
160:             foreach ($members as $member) {
161:                 if ($member->blocksPurge($space, $messageId)) {
162:                     throw new MessageRejectedException(reason: 'purge_blocked');
163:                 }
164:             }
165: 
166:             foreach ($members as $member) {
167:                 $member->purge($space, $message);
168:             }
169:             $this->retention->mark(
170:                 space: $space,
171:                 resourceType: 'message',
172:                 resourceId: $messageId,
173:                 retention: 'resource_purged',
174:             );
175:             $message->forceDelete();
176:         });
177:     }
178: 
179:     /**
180:      * Cursor-paginated channel history, newest first (ADR-003). The limit is
181:      * clamped to the configured maximum by the repository.
182:      *
183:      * @return CursorPaginator<int, Message>
184:      */
185:     public function history(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator
186:     {
187:         return $this->messages->getHistory(
188:             channelId: (string) $channel->getKey(),
189:             cursor: $cursor,
190:             limit: $limit ?? $this->pagination->defaultLimit,
191:             space: $channel->chatomSpaceId(),
192:         );
193:     }
194: 
195:     /**
196:      * The space a message lives on, read from its discriminator column — the
197:      * 'default' space name when the column is null (the child-row write keys on the
198:      * concrete space name, mirroring AttachNodes).
199:      */
200:     private function spaceOf(Message $message): string
201:     {
202:         return $message->chatomSpaceId();
203:     }
204: 
205:     private function finishMessageMutation(Message $message, MessageTransitionResult $result): Message
206:     {
207:         if ($result->code === MessageTransitionCode::StaleRevision
208:             || $result->code === MessageTransitionCode::InvalidIntent) {
209:             throw MessageTransitionException::fromOutcome(
210:                 outcome: $result->code->value,
211:                 message: "Message [{$message->getKey()}] transition was rejected [{$result->code->value}].",
212:             );
213:         }
214: 
215:         if (! $result->message instanceof Message) {
216:             throw MessageTransitionException::fromOutcome(
217:                 outcome: MessageTransitionCode::InvalidIntent->value,
218:                 message: "Message [{$message->getKey()}] transition finished without a row.",
219:             );
220:         }
221: 
222:         return $result->message;
223:     }
224: }

### FINAL SOURCE packages/core/src/Plugins/Internal/PluginContributions.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Plugins\Internal;
6: 
7: use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
8: use Chatom\Diagnostics\Contracts\HealthCheck;
9: use Chatom\Messages\Contracts\MessageContributor;
10: use Chatom\Messages\Contracts\MessagePurgeMember;
11: use Chatom\Outbox\Contracts\OutboxConsumer;
12: use Chatom\Repair\Contracts\ProjectionRebuilder;
13: use Chatom\Retention\Contracts\RetentionPruner;
14: use Chatom\Spaces\Space;
15: use Illuminate\Contracts\Container\Container;
16: use LogicException;
17: 
18: /**
19:  * The one read path of core consumers to plugin contributions: class names come from the compiled graph of the
20:  * current RuntimeDefinitions, instances from the container (resolved per call, as tagged services were).
21:  */
22: final readonly class PluginContributions
23: {
24:     public function __construct(private Container $container) {}
25: 
26:     public function graph(): CompiledPluginGraph
27:     {
28:         return $this->container->make(RuntimeDefinitions::class)->plugins;
29:     }
30: 
31:     /** @return list<MessageContributor> */
32:     public function messageContributors(): array
33:     {
34:         return $this->make($this->graph()->messageContributors, MessageContributor::class);
35:     }
36: 
37:     /** @return list<string> relations every message read eager-loads for the space */
38:     public function messageEagerLoads(Space $space): array
39:     {
40:         $relations = [];
41:         foreach ($this->messageContributors() as $contributor) {
42:             $relations = [...$relations, ...$contributor->eagerLoads($space)];
43:         }
44: 
45:         return array_values(array_unique($relations));
46:     }
47: 
48:     /** @return list<MessagePurgeMember> */
49:     public function purgeMembers(): array
50:     {
51:         return $this->make($this->graph()->purgeMembers, MessagePurgeMember::class);
52:     }
53: 
54:     /** @return list<OutboxConsumer> */
55:     public function outboxConsumers(): array
56:     {
57:         return $this->make($this->graph()->outboxConsumers, OutboxConsumer::class);
58:     }
59: 
60:     /** @return list<RetentionPruner> */
61:     public function pruners(): array
62:     {
63:         return $this->make($this->graph()->pruners, RetentionPruner::class);
64:     }
65: 
66:     /** @return list<HealthCheck> */
67:     public function healthChecks(): array
68:     {
69:         return $this->make($this->graph()->healthChecks, HealthCheck::class);
70:     }
71: 
72:     /** @return list<ProjectionRebuilder> */
73:     public function rebuilders(): array
74:     {
75:         return $this->make($this->graph()->rebuilders, ProjectionRebuilder::class);
76:     }
77: 
78:     /** @return list<string> allowed values of a telemetry label contributed by plugins */
79:     public function telemetryLabels(string $label): array
80:     {
81:         return $this->graph()->telemetryLabels[$label] ?? [];
82:     }
83: 
84:     /** @return array<string, array{0: string, 1: class-string}> entity key => [table suffix, base model] */
85:     public function spaceEntities(): array
86:     {
87:         return $this->graph()->spaceEntities;
88:     }
89: 
90:     /**
91:      * @template T of object
92:      *
93:      * @param  list<class-string>  $classes
94:      * @param  class-string<T>  $type
95:      * @return list<T>
96:      */
97:     private function make(array $classes, string $type): array
98:     {
99:         $instances = [];
100:         foreach ($classes as $class) {
101:             $instance = $this->container->make($class);
102: 
103:             if (! $instance instanceof $type) {
104:                 throw new LogicException("Plugin contribution {$class} does not implement {$type}.");
105:             }
106:             $instances[] = $instance;
107:         }
108: 
109:         return $instances;
110:     }
111: }

### FINAL SOURCE packages/core/src/Messages/Internal/Views/MessageViewMapper.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Views;
6: 
7: use ArrayObject;
8: use Chatom\Actors\Data\ActorRef;
9: use Chatom\Channels\Data\ChannelId;
10: use Chatom\Documents\Data\MessageDocument;
11: use Chatom\Documents\Data\ResolvedExtension;
12: use Chatom\Messages\Data\MessageId;
13: use Chatom\Messages\Data\MessageView;
14: use Chatom\Messages\Internal\MessageExtensionResolver;
15: use Chatom\Messages\Models\Message;
16: use Chatom\Plugins\Internal\PluginContributions;
17: use Chatom\Reactions\Internal\Views\ReactionViewMapper;
18: use Chatom\Spaces\Space;
19: use DateTimeImmutable;
20: use DateTimeInterface;
21: use Illuminate\Database\Eloquent\Collection;
22: 
23: final readonly class MessageViewMapper
24: {
25:     public function __construct(
26:         private ReactionViewMapper $reactions,
27:         private MessageExtensionResolver $nodes,
28:     ) {}
29: 
30:     /** @param list<ResolvedExtension>|null $resolvedNodes */
31:     public function map(Message $message, Space $space, ?array $resolvedNodes = null, bool $loadContributions = true): MessageView
32:     {
33:         if ($loadContributions) {
34:             $message->loadMissing(app(PluginContributions::class)->messageEagerLoads($space));
35:         }
36:         $content = $message->getAttribute('content');
37:         $summary = $message->getAttribute('reaction_summary');
38: 
39:         return new MessageView(
40:             id: MessageId::from($message->getKey()),
41:             channel: ChannelId::from($message->getAttribute('channel_id')),
42:             sender: ActorRef::of($message->getAttribute('sender_type'), $message->getAttribute('sender_id')),
43:             type: $message->type,
44:             status: $message->status,
45:             content: MessageDocument::fromArray(is_array($content) ? $content : ['type' => 'doc', 'content' => []]),
46:             body: (string) $message->getAttribute('body'),
47:             silent: (bool) $message->getAttribute('silent'),
48:             replyTo: $this->id($message->getAttribute('reply_to_id')),
49:             parent: $this->id($message->getAttribute('parent_id')),
50:             replyCount: (int) $message->getAttribute('reply_count'),
51:             reactions: $this->reactions->summary(is_array($summary) ? $summary : []),
52:             clientMessageId: $this->nullableString($message->getAttribute('client_message_id')),
53:             position: (int) $message->getAttribute('position'),
54:             revision: (int) $message->getAttribute('revision'),
55:             extraData: $this->array($message->getAttribute('extra_data')),
56:             nodes: $resolvedNodes ?? $this->nodes->resolve(message: $message, space: $space->getId()),
57:             contributions: $this->contributions($message),
58:             extra: [],
59:             editedAt: $this->date($message->getAttribute('edited_at')),
60:             createdAt: $this->date($message->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
61:             updatedAt: $this->date($message->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
62:             reactionSummary: is_array($summary) ? $summary : null,
63:         );
64:     }
65: 
66:     /**
67:      * @param  list<Message>  $messages
68:      * @return array<string, MessageView>
69:      */
70:     public function mapMany(array $messages, Space $space, bool $loadContributions = true): array
71:     {
72:         $relations = app(PluginContributions::class)->messageEagerLoads($space);
73: 
74:         if ($loadContributions && $relations !== [] && $messages !== []) {
75:             new Collection($messages)->loadMissing($relations);
76:         }
77:         $nodes = $this->nodes->resolveMany(messages: $messages, space: $space->getId());
78:         $views = [];
79:         foreach ($messages as $message) {
80:             $id = (string) $message->getKey();
81:             $views[$id] = $this->map($message, $space, $nodes[$id] ?? [], $loadContributions);
82:         }
83: 
84:         return $views;
85:     }
86: 
87:     private function id(mixed $value): ?MessageId
88:     {
89:         return is_string($value) || is_int($value) ? MessageId::from($value) : null;
90:     }
91: 
92:     private function date(mixed $value): ?DateTimeImmutable
93:     {
94:         return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
95:     }
96: 
97:     /** @return array<string, mixed>|null */
98:     private function array(mixed $value): ?array
99:     {
100:         return $value instanceof ArrayObject ? $value->getArrayCopy() : (is_array($value) ? $value : null);
101:     }
102: 
103:     private function nullableString(mixed $value): ?string
104:     {
105:         return is_string($value) ? $value : null;
106:     }
107: 
108:     /** @return array<string, mixed> */
109:     private function contributions(Message $message): array
110:     {
111:         $fields = [];
112: 
113:         foreach (app(PluginContributions::class)->messageContributors() as $contribution) {
114:             $fields = array_merge($fields, $contribution->viewFields($message));
115:         }
116: 
117:         return $fields;
118:     }
119: }

### FINAL SOURCE packages/core/tests/Feature/Operations/AgentSenderTest.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: use Chatom\Actors\Data\ActorRef;
6: use Chatom\Actors\Enums\ActorKind;
7: use Chatom\Channels\Data\ChannelId;
8: use Chatom\Channels\Models\Channel;
9: use Chatom\Configuration\Testing\ChatomConfig;
10: use Chatom\Members\Enums\MemberRole;
11: use Chatom\Members\Exceptions\NotAMemberException;
12: use Chatom\Members\Models\ChannelMember;
13: use Chatom\Messages\Contracts\Messages;
14: use Chatom\Messages\Data\SendMessage;
15: use Chatom\Messages\Models\Message;
16: use Chatom\Operations\Pipeline\Effects;
17: use Chatom\Operations\Pipeline\Phase;
18: use Chatom\Operations\Pipeline\StageDefinition;
19: use Chatom\Testkit\Internal\Providers\TestActorProvider;
20: use Chatom\Testkit\PipelineTesting;
21: use Illuminate\Foundation\Testing\RefreshDatabase;
22: 
23: require_once dirname(__DIR__, 2).'/Fixtures/AgentSenderTest.php';
24: 
25: uses(RefreshDatabase::class);
26: 
27: it('runs an agent through the same send authorization and records its origin after commit', function (): void {
28:     CaptureAgentOrigin::$observed = [];
29:     PipelineTesting::stage(app(), StageDefinition::make('test.capture-origin')->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')->effects(Effects::None)->handledBy(CaptureAgentOrigin::class));
30:     ChatomConfig::override(['chatom.actors.providers' => [PipelineBotProvider::class, TestActorProvider::class], 'chatom.drivers.broadcast' => 'null']);
31:     $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'echo']);
32:     ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'user_type' => 'bot', 'user_id' => 'echo', 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
33:     $service = app(Messages::class);
34:     $message = $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', 'echo'), 'agent send'));
35:     expect(Message::query()->count())->toBe(1)
36:         ->and(CaptureAgentOrigin::$observed)->toBe([['origin' => ActorKind::Agent, 'actor' => 'bot:echo', 'message' => $message->message->id->value]]);
37:     expect(fn () => $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', 'outsider'), 'denied')))->toThrow(NotAMemberException::class);
38:     expect(Message::query()->count())->toBe(1)->and(CaptureAgentOrigin::$observed)->toHaveCount(1);
39: });
