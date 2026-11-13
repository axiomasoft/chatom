---
title: Members, roles and grants
description: Who may do what in a channel. Roles, the per-channel-type grant matrix, membership changes, mute and read state.
---

# Members, roles and grants

<!-- source: packages/core/src/Members/Enums/MemberRole.php, packages/core/src/Channels/Enums/ChannelAction.php, packages/core/src/Channels/Internal/ChannelTypePresets.php, packages/core/src/Channels/Data/ChannelTypeDefinition.php, packages/core/src/Members/Contracts/Members.php, packages/core/src/ReadState/Contracts/ReadState.php -->

A member holds one **role** in a channel. The channel's **type** maps each role to the **actions** it may take.
Every check (REST policies, the send pipeline, reactions, pins) uses this one matrix.

## Roles

`Chatom\Members\Enums\MemberRole`: `owner`, `moderator`, `member`, `guest`. The creator of a channel is its
owner; members passed to `CreateChannel` and added without a role are `member`. `isPrivileged()` is true for
owner and moderator; it is a label, the grants decide.

## Actions and the built-in types

Actions on the built-in types are `Chatom\Channels\Enums\ChannelAction` values. Forum actions such as `create_topic` belong to the `forum_topic` type from the forum package. Putting one on `messaging`, `team` or `support` without that package fails configuration with `unknown action`.

Order in each cell: owner, moderator, member, guest.

| Action | `messaging` owner / mod / member / guest | `team` | `support` |
| --- | --- | --- | --- |
| `send_message` | ✓ ✓ ✓ ✓ | ✓ ✓ ✓ ✓ | ✓ ✓ ✓ ✓ |
| `edit_own_message` | ✓ ✓ ✓ · | ✓ ✓ ✓ · | ✓ ✓ ✓ · |
| `delete_own_message` | ✓ ✓ ✓ · | ✓ ✓ ✓ · | ✓ ✓ ✓ · |
| `delete_any_message` | ✓ ✓ · · | ✓ ✓ · · | ✓ ✓ · · |
| `add_members` | ✓ · · · | ✓ ✓ ✓ · | ✓ · · · |
| `remove_members` | ✓ ✓ · · | ✓ ✓ · · | ✓ ✓ · · |
| `update_channel` | ✓ · · · | ✓ · · · | ✓ · · · |
| `pin_message` | ✓ ✓ · · | ✓ ✓ · · | ✓ ✓ · · |
| `mute_members` | ✓ ✓ · · | ✓ ✓ · · | ✓ ✓ · · |
| `add_reaction` | ✓ ✓ ✓ ✓ | ✓ ✓ ✓ ✓ | ✓ ✓ · · |
| `interact_with_extension` | ✓ ✓ ✓ ✓ | ✓ ✓ ✓ ✓ | ✓ ✓ ✓ · |

| Flag | `messaging` | `team` | `support` |
| --- | --- | --- | --- |
| `reactions` | on | on | off |
| `threads` | off | on | off |
| `slow_mode_seconds` | 0 | 0 | 5 |
| `typing_events`, `read_events` | on | on | on |

Reacting needs both the `reactions` flag and the `add_reaction` grant, so nobody reacts in a `support` channel.
Slow mode limits how often one member may send; a faster send fails with `rate_limit_exceeded`.

## Overriding and adding types

`config('chatom.channel_types')` overrides a preset or adds a type. An entry **replaces** the type wholesale:
restate every grant you want to keep.

```php class=illustrative
// config/chatom.php
'channel_types' => [
    'announcements' => [
        'reactions' => true,
        'slow_mode_seconds' => 0,
        'grants' => [
            'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message',
                        'add_members', 'remove_members', 'update_channel', 'pin_message', 'mute_members'],
            'member' => ['add_reaction'],   // read and react only
        ],
    ],
],
```

Keys: `typing_events`, `read_events`, `reactions`, `threads`, `slow_mode_seconds` (0 to 86400), `features` (a
map of capability ids to booleans, such as `attachments`) and `grants` (role → list of actions). Unknown roles,
actions or keys fail at boot. A [space](/concepts/spaces) can restrict which types it allows with
`channelTypes()`.

## Membership

```php
use Chatom\Facades\Chatom;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Data\UnmuteMember;
use Chatom\Members\Enums\MemberRole;

Chatom::members()->add(new AddMember($channelId, $memberRef, MemberRole::Moderator, $callerRef));
Chatom::members()->remove(new RemoveMember($channelId, $memberRef, $callerRef));

// Needs the member's current revision: the `revision` column of the members table.
Chatom::members()->changeRole(new ChangeMemberRole($channelId, $memberRef, MemberRole::Owner, expectedRevision: $revision, actor: $callerRef));

Chatom::members()->mute(new MuteMember($channelId, $memberRef, new DateTimeImmutable('+1 hour'), $callerRef));
Chatom::members()->mute(new MuteMember($channelId, $memberRef, null, $callerRef));   // until unmuted
Chatom::members()->unmute(new UnmuteMember($channelId, $memberRef, $callerRef));
```

- `add` and `remove` need `add_members` and `remove_members`; `changeRole` needs `add_members`; `mute` and
  `unmute` need `mute_members`. A member may always remove (leave) and mute themselves.

- **Role ranks.** `owner` > `moderator` > `member` > `guest`. A member may change their own role only downward.
  A moderator acts only on members ranked below it. Only an owner may remove, mute or demote an owner. A refused change raises
  `ActionNotAllowedException` (`403 action_not_allowed`). REST has no role-change endpoint.
- **Removal is soft.** The member row keeps its role, join time and read position and gets `left_at`. A removed
  member is treated as a non-member. Adding the same actor again reactivates the row.
- **Mute** stores `muted_until`. A muted member's sends and reactions are refused regardless of role
  (`MessageRejectedException`, reason `muted`).
- Events: `MemberAdded`, `MemberRoleChanged` (with the previous role) and `MemberRemoved`.

REST covers adding and removing members (`POST channels/{channel}/members`, `DELETE
channels/{channel}/members/{member}`). Role changes and mute are PHP only.

## Read state

Reading is a forward-only cursor per member (`last_read_position`, `last_read_message_id`, `last_read_at`), not a
flag per message.

```php
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\TotalUnread;
use Chatom\ReadState\Data\UnreadCount;

Chatom::readState()->markRead(new MarkRead($channelId, $readerRef));           // up to the latest message
$unread = Chatom::readState()->unreadCount(new UnreadCount($channelId, $readerRef));
$total = Chatom::readState()->totalUnread(new TotalUnread($readerRef));
```

`markRead()` fires `MessagesRead` only when the cursor moves. Unread counts exclude the reader's own, silent and
deleted messages. Over REST: `POST channels/{channel}/read` and `GET channels/{channel}/unread`.

## Related

- [Authorize actors](/guides/authorize-actors)
- [Channels and messages](/concepts/channels-and-messages)
- [REST API](/reference/rest-api)
