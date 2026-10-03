---
title: Building a bot
description: Register typed bot actors, trigger queued handlers, and send progressive replies through Chatom.
---

# Building a bot

A bot is an actor identified by `ActorRef::of('bot', '1')`. It may live in a table separate from users: `user:1` and `bot:1` are different actors. Implement `Agent` on the bot model and register an `ActorProvider` whose `type()` is `bot` and whose `kind()` is `ActorKind::Agent`. Add that provider to `chatom.actors.providers` alongside your human provider. The server derives operation origin from this provider; there is no origin argument on `SendMessage`.

Declare the bot behavior in a plugin:

```php
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\PluginRegistrar;

public function register(PluginRegistrar $registrar): void
{
    $registrar->agent(new AgentDefinition(
        actorType: 'bot',
        handler: EchoHandler::class,
        trigger: MentionTrigger::class,
        maxDepth: 3,
    ));
}
```

The definitions compiler rejects duplicate agent actor types, absent or human actor providers, invalid handler or trigger classes, and invalid depth limits. Handlers and policies belong to your plugin namespace or are core SPI classes. Both are resolved from the Laravel container, so constructors may use application services. The actor's `handlerKey()` must match the registered handler's `key()`.

## Triggers and queued work

After a successful `message.send`, the `agents.trigger` stage runs after `core.dispatch-events` and after the transaction commits. It checks active channel members against registered agent definitions and queues `RunAgentHandler`. Rolling back the send does not enqueue a handler. A unique job key includes space, typed agent identity and triggering message id; the queue uniqueness lock expires after one hour. Use a shared cache for uniqueness across workers and run your Laravel queue worker for an asynchronous queue connection.

The built-in policies are:

| Policy | Rule |
| --- | --- |
| `MentionTrigger` | A typed text mention such as `@bot:1`, with an exact id boundary |
| `DirectChannelTrigger` | Channel type is `direct` |
| `ChannelTypeTrigger` | Channel type matches the configured constructor argument |
| `CommandTrigger` | The body starts with the configured command, followed by whitespace or end of text |

Bind constructor arguments for `ChannelTypeTrigger` and `CommandTrigger` in your service provider, or implement `TriggerPolicy` to combine rules. The policy receives `AgentTrigger` with space, channel, immutable incoming message, typed agent identity, channel type and depth. Human `userId` document mentions retain their current meaning; bot mentions use explicit typed text. Client/wire changes are separate from this SPI.

## Replies and progressive output

```php
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;

final readonly class EchoHandler implements AgentHandler
{
    public function key(): string { return 'echo'; }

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

## Runnable echo-bot example

`examples/echo-bot` includes a `bots` schema component, bot model and provider, mention-based echo handler, and a host fixture backed by `users`. Its `AgentScenario` suite demonstrates overlapping ids, two bots without a loop, retry receipts, commit/rollback, membership denial, draft revisions and trigger policies.

From the repository:

```bash
cd examples/echo-bot
COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
composer test
```

The fixture maps the component's logical `bots` table to the physical `bots` table using `chatom.table_names.bots`. By default the schema prefix produces `chatom_bots`; align your bot model and host table mapping when using the component. The host owns authentication and its users table.
