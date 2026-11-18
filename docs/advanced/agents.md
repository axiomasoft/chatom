---
title: Building a bot
description: Build a bot with chatom — a typed bot actor, a plugin that registers its handler and trigger, queued replies, progressive output and loop limits — using the echo-bot example.
---

# Building a bot

<!-- source: examples/echo-bot/, packages/core/src/Agents/ -->

A bot in chatom is an ordinary **actor** that belongs to a channel, plus a **handler** that runs when a trigger policy matches a message. chatom provides the plumbing: typed identity, triggers, queued execution, replies that go through the normal send path, and loop protection. It deliberately does not include an AI or HTTP client. The bridge to a language model, a search engine or another service is code you write inside a handler, so the core stays free of those dependencies.

This page builds the bot of [`examples/echo-bot`](https://github.com/axiomasoft/chatom/tree/main/examples/echo-bot), which answers `echo: <text>` when a human mentions it. It is a plugin, so read [Writing a plugin](/advanced/plugins) first if you have not.

## Concepts

| Part | What it is |
| --- | --- |
| Agent actor | A model that implements `Chatom\Agents\Contracts\Agent`, identified by a type and an id, such as `bot:1`. It may live in a table of its own: `user:1` and `bot:1` are different actors. |
| Actor provider | The `ActorProvider` for the bot type. Its `kind()` is `ActorKind::Agent`; the server derives the origin of an operation from it, so `SendMessage` has no origin argument. |
| Handler | An `AgentHandler` with a `key()` that matches the actor's `handlerKey()`. It receives the trigger and a reply port. |
| Trigger policy | A `TriggerPolicy` that decides whether a message wakes the bot. |
| Definition | An `AgentDefinition` that ties the actor type, handler and policy together. A plugin registers it with `agent()`. |

## Walkthrough: the echo bot

### Step 1 — The plugin: `src/EchoBotPlugin.php`

```php
final class EchoBotPlugin implements ChatomExtension, ExtensionPlugin, WithSchema
{
    use OwnsSchema;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.echo-bot');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->schema(BotsSchema::class)->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class));
    }
}
```

The plugin owns two things: the `bots` schema and one agent definition. `EchoBotServiceProvider` registers the plugin with `Plugins::add()` before the definitions compile.

The definitions compiler rejects duplicate agent actor types, absent or human actor providers, invalid handler or trigger classes and invalid depth limits. Handlers and policies belong to your plugin namespace or are core SPI classes. Both are resolved from the Laravel container, so constructors may use application services.

### Step 2 — The bots table: `src/Schema/`

`BotsSchema` is a schema component (`acme_bots`, logical table `bots`, no dependencies) and `V1_CreateBots` creates the table with an integer `id` and a `name`. It applies to the `default` space only. See [Schema lifecycle](/advanced/schema).

### Step 3 — The bot model: `src/Bot.php`

```php
final class Bot extends Model implements Agent
{
    protected $table = 'bots';

    public function getChatomId(): string|int
    {
        return (string) $this->getKey();
    }

    public function handlerKey(): string
    {
        return 'echo';
    }
}
```

An `Agent` is an `Actor` (id, name and avatar) with one more method, `handlerKey()`, which selects the handler.

### Step 4 — The actor provider: `src/BotActorProvider.php`

```php
final readonly class BotActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach (Bot::query()->whereKey($ids)->get() as $bot) {
            $actors[(string) $bot->getKey()] = $bot;
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof Bot;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
```

`fromRequest()` returns `null` because a bot never authenticates over REST; it acts through the handler. Add the provider to `chatom.actors.providers` next to your human provider.

### Step 5 — The handler: `src/EchoHandler.php`

```php
final readonly class EchoHandler implements AgentHandler
{
    public function key(): string
    {
        return 'echo';
    }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        $reply->send('echo: '.$trigger->message->body);
    }
}
```

The handler never touches message rows. It asks the reply port to send, and the port goes through `Messages::send`.

### Step 6 — Wire it into the host

The host adds `BotActorProvider` and its human provider to `chatom.actors.providers`, maps `chatom.table_names.bots` to `bots`, and adds the bot as a member of a channel. The example fixture (`tests/Support/EchoFixture.php`) creates `users.id=1` and `bots.id=1`; they resolve to different actor models. By default the schema prefix produces `chatom_bots`, so align your bot model's table with the mapping.

When a human mentions two bots in one message, each sends one `echo: <text>` reply. Bot-origin echoes do not retrigger either bot, and a retried job replays the persisted replies instead of sending new ones.

### Step 7 — Test it

`examples/echo-bot/tests/EchoBotTest.php` is a single class that extends the testkit's `AgentScenario` and uses the fixture trait. [Testing plugins](/advanced/testing-plugins#testing-a-bot) lists what the scenario covers.

## Triggers and queued work

After a successful `message.send`, the `agents.trigger` stage runs after `core.dispatch-events` and after the transaction commits. It checks active channel members against registered **legacy** agent definitions and queues `RunAgentHandler`. Durable definitions are skipped here: `CaptureAgentInvocations` writes their invocation intent before commit, and `chatom:relay` recovers a lost wake. Rolling back the send does not enqueue a legacy handler. Legacy enqueue is **best-effort**, not durable: a process crash between commit and dispatch can produce zero handler calls. After enqueue, execution is **at-least-once**: retries can run the handler more than once. The queue uniqueness lock expires after one hour; it does not provide permanent deduplication. Use a shared cache for uniqueness across workers and run your Laravel queue worker for an asynchronous queue connection.

Before dispatch, the trigger is bound with `withInvocation($handlerKey)`, using the agent actor's handler key. `invocationKey()` returns a SHA-256 hash of versioned JSON containing the canonical tenant segment (`central` without a tenant), space, triggering message id, agent type, agent id and handler key. The bound key travels with the serialized job and stays the same on retries. Calling `invocationKey()` on an unbound trigger throws `LogicException('Invocation is not bound')`; constructing a trigger still takes the same arguments. Handlers must deduplicate external calls using `invocationKey()`, for example as a provider's idempotency key. Opt-in durable handlers use that same identity in the delivery ledger and in reply slots; see [Durable agents](/upgrade#durable-agents). Legacy queue jobs are not upgraded automatically.

The built-in policies are:

| Policy | Rule |
| --- | --- |
| `MentionTrigger` | The message mentions the agent with a structured `mention` node: `attrs.actorType` and `attrs.actorId` are the agent's `ActorRef`, so `bot:1` and `user:1` are different mentions. Plain text such as `@bot:1` is not a mention |
| `TextMentionTrigger` | Explicit opt-in for text: the typed handle `@bot:1` appears as a whole token — not part of a longer id (`@bot:10`, `@bot:1-x`), not preceded by a word character (`mail@bot:1`), and not inside a code span, a fenced block or a quoted (`>`) line |
| `DirectChannelTrigger` | Channel type is `direct` |
| `ChannelTypeTrigger` | Channel type matches the configured constructor argument |
| `CommandTrigger` | The body starts with the configured command, followed by whitespace or end of text |

Bind constructor arguments for `ChannelTypeTrigger` and `CommandTrigger` in your service provider, or implement `TriggerPolicy` to combine rules. The policy receives `AgentTrigger` with space, channel, immutable incoming message, typed agent identity, channel type and depth. Whatever the policy says, the stage only asks it for an agent that is an active member of the channel, within the origin allowlist and the depth limit of its definition. An agent answers in plain text, so a structured mention never travels through a reply; a loop of agents that summon each other exists only where `TextMentionTrigger` is chosen, and the depth limit stops it. To opt in, register `TextMentionTrigger::class` as the trigger of the agent definition.

## Replies and progressive output

```php
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;

final readonly class ProgressiveHandler implements AgentHandler
{
    public function key(): string { return 'progressive'; }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        $draft = $reply->draft('Thinking…');
        $reply->revise($draft, 'echo: '.$trigger->message->body);
    }
}
```

`send()` and `draft()` return a `MessageId`. A draft is an ordinary message; `revise()` edits it through `Messages::edit`, reads the current revision and submits the expected revision for optimistic concurrency. An unchanged revision body is a no-op. The reply port permits revisions only of messages returned by its own sends; `edit()` remains an alias for existing handlers.

All sends use `Messages::send`: membership, channel permissions, filters, pipeline stages, events and receipts apply. Removing the bot's membership before the queued send produces `NotAMemberException`. No handler should write message rows directly.

Reply sends use deterministic receipt keys `agent:<actorType>:<agentId>:<triggerMessageId>`, with `:<n>` for subsequent sends. Long keys use `agent:` plus a SHA-256 digest to fit the API limit. Job retries reuse the original trigger snapshot and sequence. Repeating the same handler output replays existing messages; a different body under the same key is a receipt conflict. Keep output and send order deterministic across retries. Revisions and external handler side effects have no separate durable inbox or execution receipt. A handler that performs several changing revisions must itself account for retries.

## Loop limits and delivery limits

Agent-origin messages are ignored by default, even when they mention another bot. To permit selected agent types, set `allowedAgentOrigins: ['assistant']` on the receiving definition. These types must have registered agent providers. Depth starts at zero for human messages; every reply stores the next depth in `extra_data['chatom.agent.depth']`. A response exceeding `maxDepth` is stopped and increments `agents.loop_stopped`. An operation-local `AgentDepth` fact accompanies trigger dispatch. Never accept a human-supplied origin as authority.

An after-commit queue dispatch is not a durable inbox: a process crash between commit and dispatch can lose the trigger. Queue retries and unique jobs reduce duplicate execution, while send receipts prevent duplicate persisted replies. They do not promise exactly-once execution, automatic recovery of a lost trigger, or idempotency for HTTP calls made by a handler. There is no native streaming protocol here; the progressive reply port supports a separate integration. Core has no LLM or HTTP client dependency.

## Run the example

From the repository:

```bash
cd examples/echo-bot
COMPOSER_ROOT_VERSION=1.0.0 composer install
composer test
```

Tests use SQLite in memory. With an asynchronous queue connection, run a Laravel queue worker and use a shared cache for uniqueness. The host owns authentication and its users table.
