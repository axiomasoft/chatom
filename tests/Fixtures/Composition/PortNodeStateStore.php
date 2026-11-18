<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReconciliation;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Disposable owner implementation. It only queries its own table and never authorizes operations. */
final class PortNodeStateStore implements NodeStateStore
{
    public static int $reads = 0;

    public static string $resultMode = 'valid';

    public static function createTable(): void
    {
        Schema::create('p2_node_states', function (Blueprint $table): void {
            foreach (['space' => 64, 'message' => 64, 'channel' => 64, 'slug' => 96, 'instance' => 128] as $column => $length) {
                $table->string($column, $length);
            }
            $table->integer('version');
            $table->text('data');
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->primary(['space', 'message', 'slug', 'instance']);
        });
    }

    private function query(NodeStateKey $key): Builder
    {
        $this->owner($key);

        return DB::table('p2_node_states')->where([
            'space' => $key->space->value, 'message' => $key->message->value,
            'slug' => $key->nodeSlug, 'instance' => $key->instanceId,
        ]);
    }

    private function owner(NodeStateKey $key): void
    {
        if ($key->space->value !== 'default' || ! in_array($key->nodeSlug, ['fixture.counter', 'fixture.other'], true)) {
            throw new LogicException('Wrong owner, component or space.');
        }
    }

    public function persist(NodeStateWrite $write): void
    {
        app(MessageReadLocks::class)->assertValid($write->locks, $write->key->space, [$write->channel]);
        $query = $this->query($write->key);
        $existing = (clone $query)->lockForUpdate()->first();
        $type = $write->reference === ReferencePolicy::Snapshot ? null : $write->sourceType;

        if ($type !== null && $type !== '' && $type !== ($existing->source_type ?? null)
            && preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $type) !== 1) {
            throw ValidationException::withMessages(['content' => ['source.type must be a morph alias.']]);
        }
        $metadata = ['version' => $write->version, 'source_type' => $type === '' ? null : $type,
            'source_id' => $write->reference === ReferencePolicy::Snapshot ? null : $write->sourceId];

        if ($existing !== null) {
            $query->update($metadata);

            return;
        }
        DB::table('p2_node_states')->insert([
            'space' => $write->key->space->value, 'message' => $write->key->message->value,
            'channel' => $write->channel->value, 'slug' => $write->key->nodeSlug, 'instance' => $write->key->instanceId,
            'data' => json_encode($write->reference === ReferencePolicy::Reference ? [] : $write->data, JSON_THROW_ON_ERROR),
            ...$metadata,
        ]);
    }

    public function reconcile(NodeStateReconciliation $reconciliation): void
    {
        app(MessageReadLocks::class)->assertValid($reconciliation->locks, $reconciliation->space, [$reconciliation->channel]);
        foreach ($reconciliation->nodeSlugs as $slug) {
            $this->owner(new NodeStateKey($reconciliation->space, $reconciliation->message, $slug, 'validation'));
        }
        $query = DB::table('p2_node_states')->where('space', $reconciliation->space->value)
            ->where('message', $reconciliation->message->value)->whereIn('slug', $reconciliation->nodeSlugs);
        // Complete retained set: chunks are never interpreted as independent reconciliation sets.
        foreach ($reconciliation->retained as $reference) {
            $query->where(fn (Builder $keep) => $keep->where('slug', '!=', $reference->nodeSlug)->orWhere('instance', '!=', $reference->instanceId));
        }
        $query->delete();
    }

    public function exists(NodeStateKey $key): bool
    {
        return $this->query($key)->exists();
    }

    public function readMany(NodeStateReadBatch $batch): array
    {
        self::$reads++;

        if ($batch->references === []) {
            return [];
        }

        if ($batch->consistency === MessageReadConsistency::CurrentLocked) {
            $channels = array_map(fn ($snapshot) => $snapshot->id, app(MessageReadLocks::class)->channelSnapshots($batch->locks));
            app(MessageReadLocks::class)->assertValid($batch->locks, $batch->space, $channels);
        }
        $query = DB::table('p2_node_states')->where('space', $batch->space->value)
            ->where(function (Builder $query) use ($batch): void {
                foreach ($batch->references as $reference) {
                    $this->owner(new NodeStateKey($batch->space, $reference->message, $reference->nodeSlug, $reference->instanceId));
                    $query->orWhere(fn (Builder $pair) => $pair->where([
                        'message' => $reference->message->value, 'slug' => $reference->nodeSlug, 'instance' => $reference->instanceId,
                    ]));
                }
            });

        if ($batch->consistency === MessageReadConsistency::CurrentLocked) {
            $query->sharedLock();
        }
        $result = [];
        foreach ($query->get() as $row) {
            if ($batch->consistency === MessageReadConsistency::CurrentLocked) {
                app(MessageReadLocks::class)->assertValid($batch->locks, $batch->space, [ChannelId::from($row->channel)]);
            }
            $result[] = new NodeStateSnapshot(new NodeStateReference(MessageId::from($row->message), $row->slug, $row->instance), $row->version, json_decode($row->data, true, 64, JSON_THROW_ON_ERROR));
        }

        if (self::$resultMode === 'duplicate' && $result !== []) {
            $result[] = $result[0];
        }

        if (self::$resultMode === 'foreign') {
            $result[] = new NodeStateSnapshot(new NodeStateReference(MessageId::from('foreign'), 'fixture.counter', 'foreign'), 1, []);
        }

        return $result;
    }
}

final class PortStatePlugin implements ChatomExtension, ExtensionPlugin
{
    public static NodeDefinition $definition;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('fixture.state');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->node(self::$definition);
    }
}
