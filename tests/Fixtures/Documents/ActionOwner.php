<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Documents;

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Enums\MessageReadConsistency;
use Illuminate\Support\Facades\DB;

final class ActionOwner implements ExtensionHandlerV2, NodeStateStore
{
    public static int $reads = 0;

    public static int $mutations = 0;

    public static int $projections = 0;

    public static array $values = [];

    public function persist(NodeStateWrite $write): void
    {
        app(MessageReadLocks::class)->assertValid($write->locks, $write->key->space, [$write->channel]);
        DB::table('p22_owned_nodes')->insertOrIgnore(['message_id' => $write->key->message->value, 'instance_id' => $write->key->instanceId, 'channel_id' => $write->channel->value, 'data' => json_encode($write->data, JSON_THROW_ON_ERROR)]);
    }

    public function reconcile(NodeStateReconciliation $reconciliation): void
    {
        app(MessageReadLocks::class)->assertValid($reconciliation->locks, $reconciliation->space, [$reconciliation->channel]);
        DB::table('p22_owned_nodes')->where('message_id', $reconciliation->message->value)
            ->whereNotIn('instance_id', array_map(fn ($ref) => $ref->instanceId, $reconciliation->retained))->delete();
    }

    public function exists(NodeStateKey $key): bool
    {
        return DB::table('p22_owned_nodes')->where('message_id', $key->message->value)->where('instance_id', $key->instanceId)->exists();
    }

    public function readMany(NodeStateReadBatch $batch): array
    {
        $current = $batch->consistency === MessageReadConsistency::CurrentLocked;

        if ($current) {
            $snapshots = app(MessageReadLocks::class)->channelSnapshots($batch->locks);
            app(MessageReadLocks::class)->assertValid($batch->locks, $batch->space, array_map(fn ($channel) => $channel->id, $snapshots));
        }
        self::$reads++;
        $rows = [];
        foreach ($batch->references as $reference) {
            $query = DB::table('p22_owned_nodes')->where('message_id', $reference->message->value)->where('instance_id', $reference->instanceId);
            $row = ($current ? $query->lockForUpdate() : $query)->first();

            if ($row !== null) {
                if ($current) {
                    app(MessageReadLocks::class)->assertValid($batch->locks, $batch->space, [ChannelId::from($row->channel_id)]);
                }
                $rows[] = new NodeStateSnapshot($reference, 1, json_decode($row->data, true, flags: JSON_THROW_ON_ERROR));
            }
        }

        return $rows;
    }

    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        app(MessageReadLocks::class)->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        self::$mutations++;
        self::$values[] = [$context->actionId, $context->value, $context->actor->id];
        $data = [...$context->state->data, 'action' => $context->actionId, 'value' => $context->value];
        DB::table('p22_owned_nodes')->where('message_id', $context->key->message->value)->where('instance_id', $context->key->instanceId)->update(['data' => json_encode($data, JSON_THROW_ON_ERROR)]);

        return new ExtensionActionResult(true, ['instanceId' => $context->key->instanceId, ...$data], $data, ['mine' => true]);
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        app(MessageReadLocks::class)->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        self::$projections++;

        return new NodeActionProjection(['instanceId' => $context->key->instanceId, ...$context->state->data], $context->state->data, ['mine' => true]);
    }
}
