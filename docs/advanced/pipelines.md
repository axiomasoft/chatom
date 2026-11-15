---
title: Operation pipelines
---

# Operation pipelines

Every write command runs through a compiled, immutable operation pipeline. Core stages enforce authorization, locking, and persistence; packages add stages at declared anchors without replacing those invariants. Use `php artisan chatom:pipelines [operation]` to inspect the active graph.

## Phase model

| Phase | In transaction | Allowed effects | Failure |
| --- | --- | --- | --- |
| Prepare | No | None, External | Rejects before any write |
| Authorize | No | None, External | Rejects before any write |
| Validate | No | None, External | Rejects before any write |
| Lock | Yes | None; Db for core locks | Rolls back |
| Reauthorize | Yes | None | Rolls back |
| Persist | Yes | None, Db; core stage only | Rolls back |
| Project | Yes | None, Db | Rolls back |
| Record | Yes | None, Db | Rolls back |
| AfterCommit | No | None, External | Reported; later stages continue |

`Phase::allows()` admits External effects only outside the transaction. Contributed Db effects belong in Project or Record; Lock reserves Db effects for core. Persist has exactly one mandatory core stage; a [plugin operation](/advanced/plugins#plugin-operations) has exactly one Persist stage of its own plugin instead. The runner uses the space connection and a receipt work transaction, then schedules one after-commit callback on that connection.

## Operations

This core-only graph is generated from `chatom:pipelines` in the core Testbench application. Installed companion packages may add more stages and whole operations — `chatom.forum` adds the ten `forum.*` operations, each with an Authorize stage; inspect them with `php artisan chatom:pipelines forum.create-topic`.

<!-- chatom:pipelines -->

```text
channel.archive  authorize  core.authorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.archive  lock  core.lock-channel-transition  Chatom\Channels\Internal\Pipeline\LockChannelTransition
channel.archive  reauthorize  core.reauthorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.archive  persist  core.persist-channel-archive  Chatom\Channels\Internal\Pipeline\PersistChannelArchive
channel.archive  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.archive  after_commit  broadcasting.publish-channel-archived  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.archive  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
channel.create  validate  core.validate-channel-type  Chatom\Channels\Internal\Pipeline\ValidateChannelType
channel.create  persist  core.persist-channel  Chatom\Channels\Internal\Pipeline\PersistNewChannel
channel.create  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.create  after_commit  broadcasting.publish-member-added  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.create  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
channel.delete  authorize  core.authorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.delete  lock  core.lock-channel-transition  Chatom\Channels\Internal\Pipeline\LockChannelTransition
channel.delete  reauthorize  core.reauthorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.delete  persist  core.persist-channel-delete  Chatom\Channels\Internal\Pipeline\PersistChannelDelete
channel.delete  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.delete  after_commit  broadcasting.publish-channel-deleted  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.delete  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
channel.open-direct  validate  core.validate-direct  Chatom\Channels\Internal\Pipeline\ValidateDirectSupported
channel.open-direct  persist  core.persist-direct  Chatom\Channels\Internal\Pipeline\PersistDirectChannel
channel.open-direct  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.open-direct  after_commit  broadcasting.publish-member-added  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.open-direct  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
channel.unarchive  authorize  core.authorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.unarchive  lock  core.lock-channel-transition  Chatom\Channels\Internal\Pipeline\LockChannelTransition
channel.unarchive  reauthorize  core.reauthorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.unarchive  persist  core.persist-channel-unarchive  Chatom\Channels\Internal\Pipeline\PersistChannelUnarchive
channel.unarchive  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.unarchive  after_commit  broadcasting.publish-channel-archived  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.unarchive  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
channel.update  authorize  core.authorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.update  lock  core.lock-channel-transition  Chatom\Channels\Internal\Pipeline\LockChannelTransition
channel.update  reauthorize  core.reauthorize-channel  Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation
channel.update  persist  core.persist-channel-update  Chatom\Channels\Internal\Pipeline\PersistChannelUpdate
channel.update  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
channel.update  after_commit  broadcasting.publish-channel-updated  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
channel.update  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
member.add  authorize  core.authorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.add  lock  core.lock-membership  Chatom\Members\Internal\Pipeline\LockMembership
member.add  reauthorize  core.reauthorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.add  persist  core.persist-membership-add  Chatom\Members\Internal\Pipeline\PersistMembershipAdd
member.add  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
member.add  after_commit  broadcasting.publish-member-added  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
member.add  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
member.change-role  authorize  core.authorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.change-role  lock  core.lock-membership  Chatom\Members\Internal\Pipeline\LockMembership
member.change-role  reauthorize  core.reauthorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.change-role  persist  core.persist-membership-change-role  Chatom\Members\Internal\Pipeline\PersistMembershipRole
member.change-role  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
member.change-role  after_commit  broadcasting.publish-member-role-changed  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
member.change-role  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
member.mute  authorize  core.authorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.mute  lock  core.lock-membership  Chatom\Members\Internal\Pipeline\LockMembership
member.mute  reauthorize  core.reauthorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.mute  persist  core.persist-membership-mute  Chatom\Members\Internal\Pipeline\PersistMembershipMute
member.mute  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
member.mute  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
member.remove  authorize  core.authorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.remove  lock  core.lock-membership  Chatom\Members\Internal\Pipeline\LockMembership
member.remove  reauthorize  core.reauthorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.remove  persist  core.persist-membership-remove  Chatom\Members\Internal\Pipeline\PersistMembershipRemove
member.remove  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
member.remove  after_commit  broadcasting.publish-member-removed  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
member.remove  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
member.unmute  authorize  core.authorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.unmute  lock  core.lock-membership  Chatom\Members\Internal\Pipeline\LockMembership
member.unmute  reauthorize  core.reauthorize-membership  Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange
member.unmute  persist  core.persist-membership-unmute  Chatom\Members\Internal\Pipeline\PersistMembershipUnmute
member.unmute  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
member.unmute  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
message.delete  authorize  core.authorize-delete  Chatom\Messages\Internal\Pipeline\AuthorizeMessageDelete
message.delete  lock  core.lock-message  Chatom\Messages\Internal\Pipeline\LockMessage
message.delete  reauthorize  core.reauthorize-delete  Chatom\Messages\Internal\Pipeline\AuthorizeMessageDelete
message.delete  persist  core.persist-delete  Chatom\Messages\Internal\Pipeline\PersistMessageDelete
message.delete  project  core.mark-retention  Chatom\Messages\Internal\Pipeline\MarkDeletedRetention
message.delete  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
message.delete  after_commit  broadcasting.publish-message-deleted  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
message.delete  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
message.edit  prepare  core.resolve-document  Chatom\Messages\Internal\Pipeline\ResolveEditDocument
message.edit  authorize  core.authorize-edit  Chatom\Messages\Internal\Pipeline\AuthorizeMessageUpdate
message.edit  validate  core.validate-edit  Chatom\Messages\Internal\Pipeline\ValidateEdit
message.edit  validate  core.validate-final-edit  Chatom\Messages\Internal\Pipeline\ValidateEdit
message.edit  lock  core.lock-message  Chatom\Messages\Internal\Pipeline\LockMessage
message.edit  reauthorize  core.reauthorize-edit  Chatom\Messages\Internal\Pipeline\AuthorizeMessageUpdate
message.edit  persist  core.persist-edit  Chatom\Messages\Internal\Pipeline\PersistMessageEdit
message.edit  project  core.reconcile-nodes  Chatom\Messages\Internal\Pipeline\ReconcileNodes
message.edit  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
message.edit  after_commit  broadcasting.publish-message-updated  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
message.edit  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
message.send  prepare  core.resolve-document  Chatom\Messages\Internal\Pipeline\ResolveDocument
message.send  authorize  core.authorize-sender  Chatom\Messages\Internal\Pipeline\AuthorizeSender
message.send  validate  core.validate-content  Chatom\Messages\Internal\Pipeline\ValidateContent
message.send  validate  core.validate-length  Chatom\Messages\Internal\Pipeline\ValidateLength
message.send  validate  core.validate-references  Chatom\Messages\Internal\Pipeline\ValidateReferences
message.send  validate  core.parse-mentions  Chatom\Messages\Internal\Pipeline\ParseMentions
message.send  validate  core.content-filters  Chatom\Messages\Internal\Pipeline\ApplyContentFilters
message.send  validate  core.validate-final-content  Chatom\Messages\Internal\Pipeline\ValidateContent
message.send  validate  core.validate-final-length  Chatom\Messages\Internal\Pipeline\ValidateLength
message.send  validate  core.validate-final-references  Chatom\Messages\Internal\Pipeline\ValidateReferences
message.send  validate  core.validate-final-mentions  Chatom\Messages\Internal\Pipeline\ParseMentions
message.send  validate  core.rate-limit  Chatom\Messages\Internal\Pipeline\EnforceRateLimit
message.send  lock  core.lock-channel  Chatom\Messages\Internal\Pipeline\LockChannel
message.send  reauthorize  core.reauthorize-sender  Chatom\Messages\Internal\Pipeline\AuthorizeSender
message.send  reauthorize  core.capture-push-policy  Chatom\Notifications\Internal\CapturePushDispatchPolicy
message.send  persist  core.persist-message  Chatom\Messages\Internal\Pipeline\PersistMessage
message.send  project  core.persist-mentions  Chatom\Messages\Internal\Pipeline\PersistMentions
message.send  project  core.attach-nodes  Chatom\Messages\Internal\Pipeline\AttachNodes
message.send  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
message.send  record  core.record-offline-push  Chatom\Messages\Internal\Pipeline\RecordOfflinePush
message.send  after_commit  broadcasting.publish-message-created  Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated
message.send  after_commit  core.notify-offline  Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers
message.send  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
message.send  after_commit  agents.trigger  Chatom\Agents\Internal\Pipeline\TriggerAgents
node.act  authorize  core.authorize-interaction  Chatom\Documents\Internal\Pipeline\AuthorizeInteraction
node.act  validate  core.resolve-node  Chatom\Documents\Internal\Pipeline\ResolveNode
node.act  lock  core.lock-channel  Chatom\Documents\Internal\Pipeline\LockMessageChannel
node.act  reauthorize  core.reauthorize-interaction  Chatom\Documents\Internal\Pipeline\AuthorizeInteraction
node.act  persist  core.apply-node-action  Chatom\Documents\Internal\Pipeline\ApplyNodeAction
node.act  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
node.act  after_commit  broadcasting.publish-extension-updated  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
node.act  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
pin.add  authorize  core.authorize-pin  Chatom\Pins\Internal\Pipeline\AuthorizePin
pin.add  lock  core.lock-pin  Chatom\Pins\Internal\Pipeline\LockPin
pin.add  reauthorize  core.reauthorize-pin  Chatom\Pins\Internal\Pipeline\AuthorizePin
pin.add  persist  core.persist-pin  Chatom\Pins\Internal\Pipeline\PersistPin
pin.add  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
pin.add  after_commit  broadcasting.publish-pin-added  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
pin.add  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
pin.remove  authorize  core.authorize-pin  Chatom\Pins\Internal\Pipeline\AuthorizePin
pin.remove  lock  core.lock-pin  Chatom\Pins\Internal\Pipeline\LockPin
pin.remove  reauthorize  core.reauthorize-pin  Chatom\Pins\Internal\Pipeline\AuthorizePin
pin.remove  persist  core.persist-pin  Chatom\Pins\Internal\Pipeline\PersistUnpin
pin.remove  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
pin.remove  after_commit  broadcasting.publish-pin-removed  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
pin.remove  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
reaction.add  authorize  core.authorize-reaction  Chatom\Reactions\Internal\Pipeline\AuthorizeReaction
reaction.add  lock  core.lock-reaction  Chatom\Reactions\Internal\Pipeline\LockReaction
reaction.add  reauthorize  core.reauthorize-reaction  Chatom\Reactions\Internal\Pipeline\AuthorizeReaction
reaction.add  persist  core.persist-reaction  Chatom\Reactions\Internal\Pipeline\PersistReactionAdd
reaction.add  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
reaction.add  after_commit  broadcasting.publish-reaction-added  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
reaction.add  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
reaction.remove  authorize  core.authorize-reaction  Chatom\Reactions\Internal\Pipeline\AuthorizeReaction
reaction.remove  lock  core.lock-reaction  Chatom\Reactions\Internal\Pipeline\LockReaction
reaction.remove  reauthorize  core.reauthorize-reaction  Chatom\Reactions\Internal\Pipeline\AuthorizeReaction
reaction.remove  persist  core.persist-reaction  Chatom\Reactions\Internal\Pipeline\PersistReactionRemove
reaction.remove  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
reaction.remove  after_commit  broadcasting.publish-reaction-removed  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
reaction.remove  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
read.mark  lock  core.lock-reader  Chatom\ReadState\Internal\Pipeline\LockReader
read.mark  persist  core.advance-watermark  Chatom\ReadState\Internal\Pipeline\AdvanceReadWatermark
read.mark  record  core.record-outbox  Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents
read.mark  after_commit  broadcasting.publish-messages-read  Chatom\Broadcasting\Internal\Pipeline\PublishMutation
read.mark  after_commit  core.dispatch-events  Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents
```

<!-- /chatom:pipelines -->

## Public core anchors

Use `Chatom\Operations\Pipeline\CoreStages` constants with `StageDefinition::before()` and `after()`. `CoreStages::all()` lists the supported IDs. Each anchor must exist in the same operation and phase as the contributed stage; the frozen architecture snapshot records every such placement. Existing string arguments remain supported.

The table is generated from `CoreStages` and the compiled core graph by `php scripts/generate-pipelines-doc.php` and checked by `composer test:pipelines-doc`.

<!-- chatom:core-stages -->

| Constant | Stage ID | Phase | Operations |
| --- | --- | --- | --- |
| `CoreStages::ATTACH_NODES` | `core.attach-nodes` | `project` | `message.send` |
| `CoreStages::CONTENT_FILTERS` | `core.content-filters` | `validate` | `message.send` |
| `CoreStages::DISPATCH_EVENTS` | `core.dispatch-events` | `after_commit` | All core operations |
| `CoreStages::NOTIFY_OFFLINE` | `core.notify-offline` | `after_commit` | `message.send` |
| `CoreStages::PARSE_MENTIONS` | `core.parse-mentions` | `validate` | `message.send` |
| `CoreStages::PERSIST_MENTIONS` | `core.persist-mentions` | `project` | `message.send` |
| `CoreStages::RATE_LIMIT` | `core.rate-limit` | `validate` | `message.send` |
| `CoreStages::REAUTHORIZE_DELETE` | `core.reauthorize-delete` | `reauthorize` | `message.delete` |
| `CoreStages::REAUTHORIZE_SENDER` | `core.reauthorize-sender` | `reauthorize` | `message.send` |
| `CoreStages::RECORD_OUTBOX` | `core.record-outbox` | `record` | All core operations |
| `CoreStages::VALIDATE_CONTENT` | `core.validate-content` | `validate` | `message.send` |
| `CoreStages::VALIDATE_EDIT` | `core.validate-edit` | `validate` | `message.edit` |
| `CoreStages::VALIDATE_FINAL_CONTENT` | `core.validate-final-content` | `validate` | `message.send` |
| `CoreStages::VALIDATE_FINAL_EDIT` | `core.validate-final-edit` | `validate` | `message.edit` |
| `CoreStages::VALIDATE_FINAL_LENGTH` | `core.validate-final-length` | `validate` | `message.send` |
| `CoreStages::VALIDATE_FINAL_MENTIONS` | `core.validate-final-mentions` | `validate` | `message.send` |
| `CoreStages::VALIDATE_FINAL_REFERENCES` | `core.validate-final-references` | `validate` | `message.send` |
| `CoreStages::VALIDATE_REFERENCES` | `core.validate-references` | `validate` | `message.send` |

<!-- /chatom:core-stages -->

## Add a stage

Implement `Stage`, then register a `StageDefinition` from a [plugin](/advanced/plugins) or on a space. This example rejects a phrase on `messaging` channels after core content validation:

```php
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Messages\Contracts\MessagePipeData;

final class RejectSpam implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        if ($command instanceof MessagePipeData && str_contains(mb_strtolower($command->body()), 'buy now')) {
            throw new InvalidArgumentException('Spam content.');
        }
    }
}

// In AppPlugin::register(PluginRegistrar $registrar):
$registrar->stage(StageDefinition::make('app.reject-spam')
    ->for('message.send')
    ->in(Phase::Validate)
    ->after(CoreStages::VALIDATE_CONTENT)
    ->onlyFor(channelType: 'messaging')
    ->effects(Effects::None)
    ->handledBy(RejectSpam::class));
```

Without an anchor, a stage runs after the last core stage in its phase. Use `before()` and `after()` for explicit ordering; the compiler rejects cycles and cross-phase dependencies. `core.validate-final-content`, `core.validate-final-length`, `core.validate-final-references`, `core.validate-final-mentions` and `core.rate-limit` close send validation (`core.validate-final-edit` closes edit validation): they check the final payload after every contributed normalization, so no stage may run between or after them. `onlyFor(space: '…')` scopes a stage to a space, while `requires('capability')` limits it to operations with that capability. The declared `effects()` must match the phase; the compiler rejects network effects inside the transaction.

For a space-specific contribution, call `$space->stage($definition)` while defining the space. Space definitions are compiled before operations run, not mutated per request.

## Operation context

`OperationContext` exposes the fixed operation ID, space, connection, actor, origin, channel type, current phase, and command. `replaceCommand()` accepts a normalized copy of the same command class only in Prepare or Validate and cannot change its identity — target space, actor, channel, target or receipt key (`PIPELINE_IDENTITY_CHANGED`). `put()` writes one fact under its concrete class; `get()` and `has()` read it. Facts are write-once, and nested operations have distinct contexts. A core Persist stage may call `markUnchanged()`, skipping Project, Record, and AfterCommit.

Companion stages consume public facts such as `Messages\\Pipeline\\SentMessage` and committed mutation projections; they do not import core Internal commands or transition outcomes. Project contributions can hydrate the sent model. Committed mutation views are published in Record after all Project stages, so AfterCommit sees complete state. See [ADR-0005](/architecture/adr/0005-operation-facts-at-package-seams).

## Failures and delivery

| Scenario | Domain rows | Receipt | Outbox | External effects |
| --- | --- | --- | --- | --- |
| Validate rejects | None | Not created | None | None |
| Project rejects | Rolled back | Rolled back when keyed | Rolled back | None |
| Record rejects after outbox staging | Rolled back | Rolled back when keyed | Rolled back | None |
| AfterCommit fails | Committed | Committed | Committed | Failure reported; later stages continue |
| Same client key replays | No second write | Replayed | No second row | No second effect |

AfterCommit effects are best-effort and at-most-once per accepted run; they are not a durable retry queue. Configured broadcast, push, agent, search and audit intents are written before commit; this phase only wakes them. Webhooks keep their own ledger. The runner waits for the outermost commit and discards callbacks on rollback.

An operation may run inside a transaction the host opened on the space connection: its writes join that transaction (a savepoint), and its after-commit stages wait for the host's commit. Reauthorize and an idempotent replay decide on rows as committed now, never on an older snapshot of the host's transaction (MySQL `REPEATABLE READ` fixes the snapshot at the host's first plain read): the Lock stages lock the target rows, and the runner runs Reauthorize — the receipt gate a replay — in a decision frame where every seat read, also through `Authorizer` or a space policy, is a locking read of the seat as committed now, held for the rest of the frame. A contributed Reauthorize stage decides on rows it locked itself or reads through `Authorizer`, never on a plain read of its own after the lock.

Lock in one order (I1): rows shared by many channels first (forum categories and tags), then the channel row (exclusive; `read.mark` takes it shared), then the seat and the rows the operation targets (message, topic, votes, node state). A plugin operation on a channel locks the channel row in its Reauthorize stage before it asks the `Authorizer`. Every operation meets the others at the channel row, so none waits for a seat and a message that another holds in the opposite order; the one operation that shares the channel, `read.mark`, takes seat then message like every other reader, and a new shared-channel operation has to be ordered against it; `tests/Integration/Pipelines/LockOrderTest.php` checks the order for every registered operation on PostgreSQL and MySQL. Stages never lock or query models themselves: their repositories do.

## Upgrading and testing

Replace legacy send-only pipe registration, per-space pipe lists, and type-specific extra-pipe configuration with operation stages. Register a stage for `message.send` in its intended phase; keep the former authorization and side-effect boundaries. The [extension guide](/advanced/extending) shows a minimal stage.

Run `php artisan chatom:pipelines` to inspect the final compiled graph, `php scripts/generate-pipelines-doc.php --check` to check this page, and the pipeline tests to verify constraints. `UnsafePipelineOverrides` exists only for Chatom's own tests; application and companion code cannot replace mandatory core stages.
