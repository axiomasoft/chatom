---
title: Authorize actors
description: Make your models chat members, resolve the acting actor for REST requests, and control what each role may do per channel type.
---

# Authorize actors

<!-- source: packages/core/src/Actors/Contracts/Actor.php, packages/core/src/Actors/Contracts/ActorProvider.php, packages/core/src/Channels/Enums/ChannelAction.php, packages/core/src/Members/Enums/MemberRole.php, packages/core/config/chatom.php -->

chatom owns no users table and no login. You decide who may take part in a chat, and chatom decides what a member may do inside a channel. Three pieces fit together: the **actor** (who), the **role** (what rank in a channel) and the **grant matrix** (what that rank may do).

## 1. Make a model an actor

Implement `Chatom\Actors\Contracts\Actor` on any model that can send or receive messages:

```php class=illustrative
use Chatom\Actors\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;

final class User extends Model implements Actor
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return $this->avatar_url;
    }
}
```

Application code then names actors with `Chatom\Actors\Data\ActorRef::of('user', $user->getChatomId())`. The first argument is the actor **type**; ids may overlap across types.

## 2. Tell chatom who is calling

For REST, chatom needs the acting actor of each request. The built-in `user` provider uses the model in `chatom.actors.user_model` (`CHATOM_USER_MODEL`) and Laravel's authenticated user. A request without an actor gets `401`.

Bots and other actor tables need a provider of their own. Implement `Chatom\Actors\Contracts\ActorProvider` — it names one stable `type()` and `kind()`, resolves ids to actors with `resolveMany()`, claims its own actor instances in `recognizes()`, and reads the actor from a request in `fromRequest()` — and list it:

```php class=illustrative
// config/chatom.php
'actors' => [
    'providers' => [App\Chat\BotActorProvider::class],
    'user_model' => env('CHATOM_USER_MODEL'),
],
```

## 3. Roles

A member holds one role in a channel: `owner`, `moderator`, `member` or `guest` (`Chatom\Members\Enums\MemberRole`). The creator of a channel is its owner.

## 4. Grants

What a role may do is a list of `Chatom\Channels\Enums\ChannelAction` values on the **channel type**: send, edit and delete messages, add or remove members, update the channel, pin, mute, react, interact with extension nodes and so on. The four built-in types — `messaging`, `direct`, `team` and `support` — ship a matrix each. Override or add types in `config/chatom.php`:

```php class=illustrative
'channel_types' => [
    'broadcast' => [
        'reactions' => false,
        'grants' => [
            'owner'  => ['send_message', 'update_channel', 'delete_any_message'],
            'member' => [],   // read-only audience
        ],
    ],
],
```

An entry for an existing type **replaces** that type wholesale; restate every grant you want to keep.

## What is checked where

| Entry point | Check |
| --- | --- |
| REST | A channel or message the actor cannot view is `404` (`channel_not_found` or `message_not_found`). A visible channel without the grant is `403 action_not_allowed`. |
| `message.send` | The pipeline authorizes the sender before the content is validated and again under the channel lock. |
| Direct PHP service calls | Pipeline operations authorize the actor you pass. Pass the real acting `ActorRef`, never a stand-in. |

A muted member is denied before the grants are consulted. A member who left (a soft leave) has no active seat.

Full tables: [Members, roles and grants](/concepts/members-and-grants).
