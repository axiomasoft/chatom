---
title: Realtime and webhooks
description: Install the chatom full metapackage — core, attachments, webhooks, broadcasting and presence — and send a first message that reaches a subscribed client.
---

# Realtime and webhooks

<!-- source: packages/full/composer.json, packages/core/config/chatom.php, packages/broadcasting/config/chatom-broadcasting.php, packages/core/src/Internal/Console/InstallCommand.php, packages/core/js/core/chat.ts, packages/core/js/core/transport.ts -->

The [quick start](/getting-started/quick-start) uses the bare core. This tutorial installs the metapackage `axiomasoft/chatom-full`, turns on realtime delivery, sends a message over REST and receives it in a client.

## What `chatom-full` installs

| Package | Adds |
| --- | --- |
| `axiomasoft/chatom` | The core: channels, members, messages, reactions, pins, mentions, the REST API. |
| `axiomasoft/chatom-attachments` | Uploads behind a storage driver and a sweep for abandoned ones. |
| `axiomasoft/chatom-webhooks` | Signed outgoing webhooks backed by the transactional outbox. |
| `axiomasoft/chatom-broadcasting` | Realtime events after commit, over a swappable driver. |
| `axiomasoft/chatom-presence` | Read receipts, typing and online presence. |

Search, forum, poll and voice-message are separate packages; see [Feature packages](/guides/feature-packages).

## 1. Install

While chatom is a release candidate, allow RC dependencies once:

```sh
composer config minimum-stability RC
composer config prefer-stable true
composer require axiomasoft/chatom-full
```

Every provider is auto-discovered. Then run the installer, which publishes the config, asks for the primary-key strategy and offers to run the migrations:

```sh
php artisan chatom:install
```

Packages that arrive later bring their own tables. After installing or removing a package, write and run the migrations again:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Check the result:

```sh
php artisan chatom:doctor
```

## 2. Make your user an actor

Implement `Chatom\Actors\Contracts\Actor` on your user model and set `CHATOM_USER_MODEL` to it. Step 0 of the [quick start](/getting-started/quick-start#_0-make-a-model-actor) shows the three methods.

## 3. Choose a broadcast driver

The default driver is `null`, which publishes nothing. Pick a real one in `.env`:

```dotenv
CHATOM_BROADCAST=echo
```

| Value | Transport |
| --- | --- |
| `echo` | Laravel broadcasting: Reverb, Pusher, Ably or any other Echo-compatible service. |
| `redis` | Redis pub/sub for an external gateway. |
| `null` | No realtime. |

Configure Laravel broadcasting itself as usual (`php artisan install:broadcasting`). chatom publishes to private channels named `chatom.channel.{channelId}` (default space), `chatom.space.{space}.channel.{channelId}` (any other space) and `chatom.user.{type}:{id}`. chatom is headless and does not authorize them: allow the actors who are active members of the channel in `routes/channels.php`.

```php class=illustrative
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('chatom.channel.{channelId}', function ($user, string $channelId) {
    return App\Chat\Membership::isActive($user, $channelId);
});

Broadcast::channel('chatom.user.{userId}', function ($user, string $userId) {
    return 'user:'.$user->getKey() === $userId;
});

// Only when you run spaces besides the default one.
Broadcast::channel('chatom.space.{space}.channel.{channelId}', function ($user, string $space, string $channelId) {
    return App\Chat\Membership::isActive($user, $channelId, $space);
});
```

`App\Chat\Membership` stands for your own check, for example a query on the chatom members table. See [Realtime broadcasting](/packages/broadcasting/) for the channel and actor naming rules.

## 4. Run the background pieces

Broadcasts, webhook delivery and bots use the queue, and the relay is a scheduled command:

```sh
php artisan queue:work
```

```php class=illustrative
// routes/console.php
Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping();
Schedule::command('chatom:webhooks:retry')->everyMinute()->withoutOverlapping();
Schedule::command('chatom:prune')->daily();
```

[Run workers](/guides/run-workers) lists every command and when you need it.

## 5. Send the first message

Create a channel and post to it over REST, as in the quick start:

```bash
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "body": "Hello from the full stack", "client_message_id": "first-1" }'
```

After the transaction commits, the broadcasting stage queues `chatom.message.created` for the private channel `chatom.channel.{channelId}` (Echo listens with `.chatom.message.created`) and the outbox intent it recorded is fanned out to subscribed webhook endpoints by the relay.

## 6. Receive it in a client

Install the TypeScript client and connect it with your Echo instance:

```sh
npm install @axiomasoft/chatom
```

```ts
import { createChatomClient, createChatomChat, LaravelEchoTransport } from "@axiomasoft/chatom";

const client = createChatomClient({
  baseUrl: "https://app.test/api/v1/chatom",
  auth: { Authorization: `Bearer ${token}` },
});

const chat = createChatomChat({
  client,
  userId: "1",
  transport: new LaravelEchoTransport(echo), // your laravel-echo instance
});

chat.connect();

const channel = chat.channel(channelId);
const { messages, unsubscribe } = await channel.watch();

messages.subscribe((list) => {
  console.log(list.map((m) => m.body));
});

channel.send("Hello back");
```

`watch()` subscribes to the channel's events, installs a snapshot of the channel from the recovery endpoint and replays any events that arrived while it was loading. It returns the `messages` signal and an `unsubscribe` function. `send()` is optimistic: the message appears at once with a generated `client_message_id` and is reconciled when the server echo arrives. If the connection drops, the client fetches what it missed after it reconnects.

The client does not bundle `laravel-echo`; you pass in the instance you already configured.

## Where next

- [Feature packages](/guides/feature-packages)
- [Frontend kits and widget](/guides/frontend)
- [Delivery guarantees](/concepts/delivery-guarantees)
- [Monitoring](/operations/monitoring)
