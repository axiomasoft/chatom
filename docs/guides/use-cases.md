---
title: Use cases
description: "Three integration recipes, each checked against a running installation: a support chat on a website, a buyer-seller chat on a marketplace and a team chat in a back office."
---

# Use cases

<!-- source: packages/core/src/Channels/Internal/ChannelTypePresets.php, packages/core/src/Channels/Data/CreateChannel.php, packages/core/src/Channels/Data/QueryChannels.php, packages/core/src/Members/Data/ChangeMemberRole.php, packages/core/src/Spaces/Space.php -->

Each recipe assumes the [installation](/getting-started/installation) and a `User` model that implements
`Actor`. `$customer`, `$agent` and the other `…Ref` variables are `ActorRef::of('user', $user->getKey())`.

## Support chat on a website

A visitor who is signed in opens a chat with your support team from a widget on the site.

**Channel type.** Use the `support` preset. Members may send, edit and delete their own messages; moderators
(your agents) may also delete any message, remove and mute members and pin; reactions are off and a 5-second slow
mode applies. A second message within 5 seconds fails with `rate_limit_exceeded`.

**Who creates the channel.** The creator becomes the channel **owner** and holds every action, including
removing your agents. Create the channel on the customer's behalf with a staff actor and seat the customer as an
ordinary member:

```php
use Chatom\Channels\Data\CreateChannel;
use Chatom\Facades\Chatom;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Enums\MemberRole;

$ticket = Chatom::channels()->create(new CreateChannel(
    type: 'support',
    createdBy: $leadRef,
    title: 'Order #1042',
    members: [$customerRef],                 // seated as `member`
    extraData: ['order_id' => 1042],
));

Chatom::members()->add(new AddMember($ticket->id, $agentRef, MemberRole::Moderator, $leadRef));
```

**The agent queue.** `Chatom::channels()->query()` lists only the channels the viewer is a member of. An agent
sees the tickets they were added to; a queue of unassigned tickets is your own table (ticket id, channel id,
status, assignee) that you update when you create the channel and add an agent.

**The widget.** Put `<chatom-widget>` on the page with the visitor's token; see
[Frontend](/guides/frontend#_5-the-widget). Anonymous visitors need an actor too: create a guest record for them
and implement `Actor` on it, with an [actor provider](/guides/authorize-actors#_2-tell-chatom-who-is-calling).

## Buyer and seller on a marketplace

Each order gets a channel between the buyer and the seller, kept apart from every other chat in the
application.

**A space for orders.** A [space](/concepts/spaces) gives the order chats their own tables:

```sh
php artisan chatom:make-space market_orders --host="App\Models\Order"
```

Register the provider under `spaces` in `config/chatom.php`, then run `chatom:schema:sync --space=market_orders`
and `migrate`. Read the [model map warning](/guides/add-a-space#steps) before you create the first channel.

**One channel per order.** Create it when the order is placed and store the channel id on the order:

```php
use Chatom\Channels\Data\CreateChannel;
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;

$space = SpaceId::from('market_orders');

$channel = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $buyerRef,
    space: $space,
    title: "Order #{$order->id}",
    members: [$sellerRef],
    extraData: ['order_id' => $order->id],
));

Chatom::messages()->send(SendMessage::text($channel->id, $buyerRef, 'Is it still available?', $space));
```

Pass the space on every call; over REST, send the `space` query parameter. A call without it looks in the
default space and fails.

**Direct channels instead.** `openDirect()` returns one deterministic channel per pair of actors, which suits a
single buyer-seller thread across orders. Its id is derived from the pair, so the space needs the `uuid7` id
strategy (`--id=uuid7`); on `ulid` or `bigint` it fails with `DirectChannelsUnsupportedException`.

## Team chat in a back office

Staff discuss work in channels inside your back office.

**Channel type.** Use the `team` preset: members may invite teammates, moderators manage members and delete any
message, and the `threads` flag is on.

```php
use Chatom\Channels\Data\CreateChannel;
use Chatom\Facades\Chatom;

$ops = Chatom::channels()->create(new CreateChannel(
    type: 'team',
    createdBy: $adminRef,
    name: 'ops',
    title: 'Operations',
    members: [$editorRef],
));
```

**Moderation.** Promote, mute and delete:

```php
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Enums\DeleteScope;

Chatom::members()->changeRole(new ChangeMemberRole(
    $ops->id, $editorRef, MemberRole::Moderator,
    expectedRevision: $memberRevision,
    actor: $adminRef,
));

Chatom::members()->mute(new MuteMember($ops->id, $supportRef, new DateTimeImmutable('+10 minutes'), $editorRef));

Chatom::messages()->delete(new DeleteMessage($messageId, $editorRef, DeleteScope::Everyone, $message->revision));
```

`changeRole()` needs the member's current revision: read it from `MemberView::$revision`, for example
`Chatom::members()->find(new FindMember($ops->id, $editorRef))?->revision`. A stale revision is rejected, so two
moderators cannot overwrite each other's change. A muted member's send fails with `MessageRejectedException` (`muted`).

**Mentions.** Mentions come from `mention` nodes in the message document, not from `@name` text. See
[Mentions](/concepts/reactions-pins-mentions#mentions).

**Archiving.** `archive()` hides a channel from lists and makes it read-only: a send, edit, reaction or pin
fails with `ChannelArchivedException` (REST `409 channel_archived`) until `unarchive()`. Reading, read receipts and
message deletion (moderation) still work.

**Live updates.** Install `axiomasoft/chatom-full`, set `CHATOM_BROADCAST=echo` and run a queue worker: Laravel
queues the broadcasts. Events arrive on `private-chatom.channel.{channelId}` as `chatom.message.created`,
`chatom.member.added` and so on. See [Realtime and webhooks](/guides/realtime-and-webhooks).
