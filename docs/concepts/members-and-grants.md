---
title: Members, roles & grants
---

# Members, roles & grants

A channel is a roster of **members**, each holding a **role**. What a role may *do* in a
channel is not hard-coded — it is read from the channel's **type**, whose
`ChannelTypeDefinition` carries a `role → action` grant matrix. Authorization (sending,
editing, moderating) resolves through a single read-only evaluator, `SenderAuthorization`,
which both the send pipeline and the HTTP policies reuse so the rules live in exactly one
place.

This page covers the membership model, the grant matrix per channel type, the three typed
presets, how a decision is actually made, and why channel types (the *behaviour* axis) are
deliberately separate from [spaces](/concepts/spaces) (the *storage* axis).

[[toc]]

## Membership

Membership is the `ChannelMember` model (`Chatom\Members\Models\ChannelMember`) — one row per
actor per channel, recording the actor's role, mute state, watermark and a denormalised
unread counter.

### The member row

The columns (from the `chatom_members` table) and their casts:

| Column                  | Type             | Meaning |
| ----------------------- | ---------------- | ------- |
| `user_id`               | actor identifier         | The `Actor` (see [`getChatomId()`](/concepts/members-and-grants)). |
| `channel_id`            | reference        | The channel this seat belongs to. |
| `channel_role`          | `MemberRole`     | `owner` · `moderator` · `member` · `guest` — cast to the enum. |
| `joined_at`             | datetime         | When the seat was created. |
| `left_at`               | datetime, null   | **Soft-leave** marker; `null` = active member. |
| `muted_until`           | datetime, null   | Mute expiry; a future value means muted (see [Mute](#mute)). |
| `last_read_message_id`  | reference, null  | The watermark — last message the member has seen. |
| `last_read_at`          | datetime, null   | Timestamp of the watermark. |
| `unread_count`          | unsigned int     | Internal repair projection, default `0`; exact unread comes from reads endpoints and viewer events. |
| `notifications`         | bool             | Per-member notification preference (default `true`). |

::: tip Uniqueness
`(channel_id, user_id)` is unique — there is at most one seat per actor per channel, whether
active or soft-left. There is also an index on `(user_id, left_at)` to make "channels I'm
active in" cheap.
:::

```php
use Chatom\Members\Models\ChannelMember;
use Chatom\Members\Enums\MemberRole;

$member->channel_role;          // MemberRole::Moderator (typed enum, not a string)
$member->channel_role->isPrivileged(); // true for Owner/Moderator, false for Member/Guest
$member->left_at;               // null while active
$member->muted_until?->isFuture(); // true while muted
```

### Roles

`MemberRole` (`Chatom\Members\Enums\MemberRole`) is a string-backed enum that only *names* the
role — it carries no grants of its own:

| Case        | Value         | `isPrivileged()` |
| ----------- | ------------- | ---------------- |
| `Owner`     | `owner`       | `true`           |
| `Moderator` | `moderator`   | `true`           |
| `Member`    | `member`      | `false`          |
| `Guest`     | `guest`       | `false`          |

```php
MemberRole::Owner->isPrivileged();     // true
MemberRole::Member->isPrivileged();    // false
```

`isPrivileged()` is a convenience for "is this a management role"; the *actual* per-action
rules come from the channel type's grant matrix, not from this method.

### Adding, removing, role changes

Membership is managed through `Chatom::members()`. Public commands identify both the target
member and optional caller with typed `ActorRef` values.

```php
use Chatom\Facades\Chatom;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;

// Add (or reactivate) a member; defaults to MemberRole::Member.
$member = Chatom::members()->add(new AddMember($channelId, $actorRef, MemberRole::Moderator, $callerRef));

// Promote / demote.
$member = Chatom::members()->changeRole(new ChangeMemberRole($channelId, $actorRef, MemberRole::Owner, actor: $callerRef));

// Soft-remove (see below).
Chatom::members()->remove(new RemoveMember($channelId, $actorRef, $callerRef));
```

Each of these emits a domain event: `MemberAdded`, `MemberRoleChanged` (carrying the
`previousRole`), and `MemberRemoved` (carrying the `userId`). See
[Events](/reference/events-and-commands).

### Soft-leave

`removeMember()` does **not** delete the row — it stamps `left_at`, leaving the historical seat
intact. This keeps the watermark, role and join time recoverable, and lets messages the
member authored keep a valid back-reference.

Because the `(channel_id, user_id)` seat is unique, re-adding a previously-departed actor
**reactivates** the same row (clearing `left_at`) rather than inserting a duplicate — so
`addMember` is the get-or-reactivate entry point, and `MemberAdded` fires whether the actor is
brand-new or rejoining.

::: warning Active vs. left
Only members with `left_at = null` are "in" the channel. `SenderAuthorization::memberOf()`
returns the **active** membership; a soft-left actor resolves to `null` and is treated exactly
like a non-member by every authorization check.
:::

### Mute

A mute is a time-boxed silence stored on the seat as `muted_until`:

```php
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Data\UnmuteMember;

// Mute for an hour.
Chatom::members()->mute(new MuteMember($channelId, $actorRef, new DateTimeImmutable('+1 hour'), $callerRef));

// Mute indefinitely (null = no expiry to clear it past).
Chatom::members()->mute(new MuteMember($channelId, $actorRef, null, $callerRef));

// Lift it.
Chatom::members()->unmute(new UnmuteMember($channelId, $actorRef, $callerRef));
```

A member counts as muted when `muted_until` is set **and in the future**
(`SenderAuthorization::isMuted()`). Muting overrides every grant: a muted member fails the
`SendMessage` and reaction checks regardless of their role (see
[How authorization resolves](#how-authorization-resolves)).

### watermark & unread

Reading is modelled as a **cursor** that advances forward, not as a per-message read flag. The
member row holds `last_read_position`, `last_read_message_id` and `last_read_at`. Its internal `unread_count` is a repair projection, not a live wire tally.
Advancing the cursor is driven by `Chatom::readState()`:

```php
// Advance to the latest message (default) or up to a specific one.
Chatom::readState()->markRead(new MarkRead($channelId, $readerRef));
Chatom::readState()->markRead(new MarkRead($channelId, $readerRef, $upToMessageId));

$count = Chatom::readState()->unreadCount(new UnreadCount($channelId, $readerRef));
$total = Chatom::readState()->totalUnread(new TotalUnread($readerRef));
```

`markRead()` only moves the cursor *forward* and fires `MessagesRead` **only when the cursor
actually moves**. The unread tally derived from the cursor excludes the reader's own messages,
`silent` messages and deleted ones. See [Read receipts & presence](/packages/presence/) for the
full surface.

## The grant matrix

What a role may do is expressed as a `role → list-of-actions` matrix that lives on the channel
type, not on the role. The actions are the `ChannelAction` enum
(`Chatom\Channels\Enums\ChannelAction`), each a *grantable capability*:

| Action               | Value                | Used by |
| -------------------- | -------------------- | ------- |
| `SendMessage`        | `send_message`       | Send pipeline (`AuthorizeSender`). |
| `EditOwnMessage`     | `edit_own_message`   | `MessagePolicy::update` (with ownership). |
| `DeleteOwnMessage`   | `delete_own_message` | `MessagePolicy::delete` (owner path). |
| `DeleteAnyMessage`   | `delete_any_message` | `MessagePolicy::delete` (moderation path). |
| `AddMembers`         | `add_members`        | `ChannelPolicy::addMember`. |
| `RemoveMembers`      | `remove_members`     | `ChannelPolicy::removeMember`. |
| `UpdateChannel`      | `update_channel`     | `ChannelPolicy::update` / `delete` / archive. |
| `PinMessage`         | `pin_message`        | `PinService::pin`. |
| `MuteMembers`        | `mute_members`       | Moderation. |
| `AddReaction`        | `add_reaction`       | `ReactionService` (with the type's `reactions` flag). |

The matrix itself is held by `ChannelTypeDefinition`
(`Chatom\Channels\Data\ChannelTypeDefinition`), a `final readonly` value object that also carries
the type's behaviour flags:

```php
final readonly class ChannelTypeDefinition
{
    public function __construct(
        public bool $typingEvents = true,
        public bool $readEvents = true,
        public bool $reactions = true,
        public bool $threads = false,
        public bool $attachments = true,
        public int $slowModeSeconds = 0,
        public array $grants = [],      // role-value => list<action-value>
    ) {}

    public function allows(MemberRole $role, ChannelAction|string $action): bool;
}
```

`allows()` is the single primitive: it looks up the role's value in `$grants` and checks
whether the action's value is in that list (strict comparison). The definition is **config-cache
safe** — `fromArray()` hydrates it from a plain scalar/array config blob, and `with()` returns
an immutable copy with selected fields overridden.

::: tip Behaviour vs. grants on one object
The definition deliberately mixes the grant matrix with cheap, synchronous behaviour flags
(`reactions`, `threads`, `slowModeSeconds`, …). It holds **only** app-global, config-cacheable
state. Infra-dependent behaviour (push, search, automod) is *not* here — those are driver
bindings resolved through `ChatManager`.
:::

## ChannelType presets

There are three built-in channel types — `messaging`, `team`, `support` — and as of the typed
refactor they are defined in **typed PHP**, not in config. `ChannelTypePresets`
(`Chatom\Channels\Internal\ChannelTypePresets`) is the source of truth, and it builds each grant matrix
**from the `ChannelAction` and `MemberRole` enums** rather than from magic strings.

::: tip Why typed presets
Grants range over *closed* sets — the finite `MemberRole` and `ChannelAction` enums. Building
the matrix from enum cases means renaming or removing a case propagates here by construction,
with no stale string literals to chase. The owner grant is literally `ChannelAction::cases()`,
so adding a new action automatically widens the owner's powers in every preset.

(By contrast, `drivers` are *open* registries a consumer extends, so they
stay as config — no enum would be appropriate there.)
:::

### The three presets at a glance

| Behaviour          | `messaging` | `team` | `support` |
| ------------------ | :---------: | :----: | :-------: |
| `typingEvents`     | on          | on     | on        |
| `readEvents`       | on          | on     | on        |
| `reactions`        | on          | on     | **off**   |
| `threads`          | off         | **on** | off       |
| `attachments`      | on          | on     | on        |
| `slowModeSeconds`  | 0           | 0      | **5**     |

- **`messaging`** — open social channel: everyone talks, moderators police the channel.
- **`team`** — like messaging, but members may also *invite* teammates, moderators get the full
  management surface, and threads are enabled.
- **`support`** — helpdesk: moderators (agents) can remove any message and throttle the channel;
  reactions are off and a 5-second slow-mode floor curbs floods.

### Grant matrices

Each cell below is taken verbatim from `ChannelTypePresets`. Owner is `ChannelAction::cases()`
(all actions) in every preset.

#### `messaging`

| Action            | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| AddMembers        | ✅    | —         | —      | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| UpdateChannel     | ✅    | —         | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅    | ✅        | ✅     | ✅    |

#### `team`

| Action            | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| AddMembers        | ✅    | ✅        | ✅     | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| UpdateChannel     | ✅    | —         | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅    | ✅        | ✅     | ✅    |

The difference from `messaging`: **members may `AddMembers`** (invite teammates).

#### `support`

| Action            | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅¹   | —¹        | —      | —     |

¹ Owner holds `AddReaction` (it is in `cases()`) and Moderator is granted it in the matrix, but
the type's `reactions` flag is **off** — so `canReact()` returns `false` for everyone (the flag
gates the grant; see [Reactions](#reactions-need-both-the-flag-and-the-grant)). `AddMembers`
and `UpdateChannel` are owner-only here.

### Overriding & extending via config

The three presets live in code; **`config('chatom.channel_types')` is the override surface**
(default `[]`). `ChannelTypeRegistry::fromConfig()` builds the registry like this:

1. Register all three typed defaults from `ChannelTypePresets::definitions()`.
2. For each type in config, hydrate a `ChannelTypeDefinition` via `fromArray()` and:
   - if the type name **matches a default**, it **replaces that default wholesale**;
   - if the type name is **new**, it is **added as a custom type**.

So an empty config yields *exactly* the three typed defaults; a non-empty config overrides or
extends them.

```php
// config/chatom.php
'channel_types' => [

    // Override a built-in: make 'support' allow reactions and drop slow-mode.
    'support' => [
        'reactions' => true,
        'slow_mode_seconds' => 0,
        'grants' => [
            'owner'     => ['send_message', 'edit_own_message', 'delete_own_message',
                            'delete_any_message', 'add_members', 'remove_members',
                            'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
            'moderator' => ['send_message', 'delete_any_message', 'add_reaction'],
            'member'    => ['send_message', 'edit_own_message', 'add_reaction'],
            'guest'     => ['send_message'],
        ],
    ],

    // Add a brand-new custom type.
    'broadcast' => [
        'reactions' => false,
        'threads' => false,
        'grants' => [
            'owner'  => ['send_message', 'update_channel', 'delete_any_message'],
            'member' => [],   // read-only audience
        ],
    ],
],
```

::: warning Override replaces, it does not merge
A config entry for an existing type **replaces the whole definition** for that type — there is
no deep-merge with the typed default. If you override `support`, restate every behaviour flag
and every grant you want to keep. (Keys absent from your array fall back to the
`ChannelTypeDefinition` constructor defaults, *not* to the preset's values.)
:::

## How authorization resolves

Authorization for a member-action is read-only and centralised. Two collaborators implement it:

- **`SenderAuthorization`** (`Chatom\Authorization\Internal\SenderAuthorization`) — the single
  read-side evaluator of *"may this actor do this action in this channel?"* No persistence, no
  `Request`. It resolves the active membership, checks the mute, and consults the channel type's
  grant matrix.
- **Policies** (`ChannelPolicy`, `MessagePolicy`) — the HTTP access layer. They do **not**
  re-implement the rules; they *reuse* `SenderAuthorization`.

### The evaluator

```php
final readonly class SenderAuthorization
{
    public function memberOf(string $channelId, string|int $userId, ?string $space = null): ?ChannelMember;
    public function allows(ChannelMember $member, ChannelAction $action, string $channelType): bool;
    public function canReact(ChannelMember $member, string $channelType): bool;
    public function isMuted(ChannelMember $member): bool;
}
```

- **`memberOf()`** returns the *active* seat (soft-left → `null`). Membership is the caller's
  precondition: a non-member has no `ChannelMember` to pass on.
- **`allows()`** is muted-then-granted: a muted member is denied outright; otherwise the type's
  `definition->allows(role, action)` decides.
- **`canReact()`** is the one composite rule (see below).

The evaluator resolves the type definition first from the in-memory `ChannelTypeRegistry`, and
falls back to hydrating from `config('chatom.channel_types')` if the type isn't registered.

### The send path

Sending a message goes through the pipeline's `AuthorizeSender` pipe (pipe 3, **before**
`PersistMessage`), which calls the evaluator and rejects with typed exceptions:

| Condition                              | Exception                  | HTTP |
| -------------------------------------- | -------------------------- | ---- |
| Not an active member                   | `NotAMemberException`      | 403  |
| Member is muted                        | `MessageRejectedException` (`reason: muted`) | 422 |
| Role not granted `SendMessage`         | `MessageRejectedException` (`reason: not_allowed`) | 422 |

```php
// Pipeline\Pipes\AuthorizeSender (essence)
$member = $this->authorization->memberOf($data->channelId, $data->sender->getChatomId(), $data->space);
if ($member === null) {
    throw NotAMemberException::forMessage(...);
}
if ($this->authorization->isMuted($member)) {
    throw new MessageRejectedException(reason: 'muted');
}
if (! $this->authorization->allows($member, ChannelAction::SendMessage, $channelType)) {
    throw new MessageRejectedException(reason: 'not_allowed');
}
```

If the channel cannot be resolved, the pipe defaults the type to `messaging` for the grant
check.

### The HTTP policies

`ChannelPolicy` and `MessagePolicy` are `readonly` (not `final`) so a space can subclass them.
They delegate every decision to the shared evaluator:

| Policy method                  | Grant required (via `SenderAuthorization::allows`) |
| ------------------------------ | -------------------------------------------------- |
| `ChannelPolicy::view`          | Active membership only. |
| `ChannelPolicy::update`        | `UpdateChannel`. |
| `ChannelPolicy::delete`        | `UpdateChannel` (delete/archive are management). |
| `ChannelPolicy::addMember`     | `AddMembers`. |
| `ChannelPolicy::removeMember`  | `RemoveMembers`. |
| `MessagePolicy::update`        | Ownership **and** `EditOwnMessage`. |
| `MessagePolicy::delete`        | `DeleteOwnMessage` if owner, else `DeleteAnyMessage`. |

`MessagePolicy` keys on ownership: ownership is `message.sender_id === actor.getChatomId()`. The
"any" branch is the moderation path — a moderator removing a message they did not write needs
`DeleteAnyMessage`.

::: tip Per-space policy override
`SpacePolicyResolver` selects the policy class for a model from its `space` discriminator: a
space may swap in its own policy via `Space::policies(['channel' => CustomChannelPolicy::class])`
and reuse the grant logic through `parent::`. The override **must extend** the matching default
policy (and be `readonly`), or resolution throws an `InvalidArgumentException` loudly rather
than at the eventual method call. An unknown/missing space falls back to the default. This is
the *space-override ?? global* rule applied to authorization.
:::

### Reactions need BOTH the flag AND the grant

Adding a reaction is the one case that consults two switches: the channel type's `reactions`
behaviour flag **and** the role's `AddReaction` grant. `canReact()` enforces both (and the
not-muted check via `allows()`):

```php
public function canReact(ChannelMember $member, string $channelType): bool
{
    if (! $this->definition($channelType)->reactions) {
        return false;                               // type disabled reactions entirely
    }
    return $this->allows($member, ChannelAction::AddReaction, $channelType);
}
```

Checking only the grant would let reactions through on a type that disabled them (e.g.
`support`); checking only the flag would ignore the role matrix. `ReactionService` reuses this
exact method, so the rule is not duplicated on the reaction path.

## Channel types vs. spaces: two orthogonal axes

Channel types and [spaces](/concepts/spaces) are **deliberately separate concerns**, and it is
worth being precise about which is which:

| | Channel type (`ChannelTypeDefinition`) | Space (`Space`) |
| --- | --- | --- |
| **Axis** | *Behaviour* — what the channel does | *Storage* — where data lives |
| **Decides** | grant matrix, reactions/threads/slow-mode, extra pipes | table/model map, id strategy, drivers, allowed types, features |
| **Shape** | config entity (typed presets + config override) | fluent builder / `ChatSpaceProvider` |
| **Scope** | app-global, config-cacheable | per embedding/tenant |

A space **references** a channel type; it does not absorb the type's configuration. The same
`team` type behaves identically whether it is created on the default space or on a custom
per-tenant space — only the storage backing changes. Conversely a space can *restrict* which
types it will create (`Space::channelTypes([...])` → `allowedChannelTypes()`), enforced at
`create()` time by `assertChannelTypeAllowed()`, but it never alters what those types *mean*.

This orthogonality is what lets you reuse a behaviour preset across many storage layouts, and
swap storage layouts without touching authorization. See [Spaces](/concepts/spaces) for the
storage axis and [Channel types](/concepts/channels-and-messages#the-type-discriminator) if you are designing a new type.

## See also

- [Channels & messages](/concepts/channels-and-messages) — the send pipeline that calls
  `AuthorizeSender`.
- [Spaces](/concepts/spaces) — the storage axis.
- [Events](/reference/events-and-commands) — `MemberAdded` / `MemberRemoved` / `MemberRoleChanged` /
  `MessagesRead`.
- [Read receipts & presence](/packages/presence/) — the watermark and unread mechanics.
