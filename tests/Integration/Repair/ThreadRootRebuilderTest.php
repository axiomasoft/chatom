<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * PRJ-THREAD-ROOT backfills messages.thread_root_id of replies stored before chatom wrote it, through the existing
 * dry-run / digest / apply protocol: a derived projection of parent_id, never a rewrite of user data.
 */
uses(RefreshDatabase::class);

function threadRepairScope(array $ids, ?string $digest = null): RepairScope
{
    return new RepairScope(
        spaceId: 'default',
        projection: ProjectionCode::ThreadRoot,
        ids: array_map(strval(...), $ids),
        actor: ActorRef::of(type: 'operator', id: 'ops-thread-root'),
        expectedDigest: $digest,
    );
}

function threadRepairChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'team',
        'created_by_type' => 'user', 'created_by_id' => '7a1e0c2d-4b5f-7a60-8c91-d2e3f4a5b6c7',
    ]);
}

/** A row as an install from before thread roots stored it: parent_id written, thread_root_id never. */
function threadRepairMessage(Channel $channel, int $position, ?Message $parent = null): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '7a1e0c2d-4b5f-7a60-8c91-d2e3f4a5b6c7',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'message '.$position,
        'silent' => false,
        'position' => $position,
        'position_source' => PositionSource::Commit,
        'parent_id' => $parent?->getKey(),
    ]);
}

function threadRootOfRow(Message $message): ?string
{
    $root = DB::table('chatom_messages')->where('id', $message->getKey())->value('thread_root_id');

    return $root === null ? null : (string) $root;
}

/** @return array{0: Message, 1: Message, 2: Message, 3: Message} root, reply, nested reply, top-level */
function threadRepairTree(): array
{
    $channel = threadRepairChannel();
    $root = threadRepairMessage($channel, 1);
    $reply = threadRepairMessage($channel, 2, $root);
    $nested = threadRepairMessage($channel, 3, $reply);
    $top = threadRepairMessage($channel, 4);

    return [$root, $reply, $nested, $top];
}

it('dry-runs the legacy replies of a thread without writing', function (): void {
    [$root, $reply, $nested, $top] = threadRepairTree();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1 && ! str_contains($query->sql, 'chatom_audit_records') && ! str_contains($query->sql, 'chatom_audit_intents') && ! str_contains($query->sql, 'chatom_audit_deliveries') && ! str_contains($query->sql, 'chatom_outbox_deliveries')) {
            $writes[] = $query->sql;
        }
    });

    $manifest = app(RepairService::class)->dryRun(threadRepairScope([$root->getKey(), $reply->getKey(), $nested->getKey(), $top->getKey()]));

    expect($manifest->outcome)->toBe(RepairOutcome::DryRun)
        ->and($manifest->projection)->toBe(ProjectionCode::ThreadRoot)
        ->and($manifest->count)->toBe(4)
        ->and($manifest->drifted)->toBe(2)
        ->and($manifest->reason)->toBeNull()
        ->and($manifest->toArray()['schema'])->toBe(RepairManifest::SCHEMA)
        ->and($writes)->toBeEmpty(json_encode($writes, JSON_THROW_ON_ERROR))
        ->and(threadRootOfRow($reply))->toBeNull()
        ->and(threadRootOfRow($nested))->toBeNull();
});

it('applies the derived root to replies only, after the digest of the dry run', function (): void {
    [$root, $reply, $nested, $top] = threadRepairTree();
    $ids = [$root->getKey(), $reply->getKey(), $nested->getKey(), $top->getKey()];
    $preview = app(RepairService::class)->dryRun(threadRepairScope($ids));

    $applied = app(RepairService::class)->apply(threadRepairScope($ids, $preview->digest));

    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and($applied->extra['applied'])->toBe(4)
        ->and(threadRootOfRow($root))->toBeNull()
        ->and(threadRootOfRow($top))->toBeNull()
        ->and(threadRootOfRow($reply))->toBe((string) $root->getKey())
        ->and(threadRootOfRow($nested))->toBe((string) $root->getKey())
        ->and(app(RepairService::class)->dryRun(threadRepairScope($ids))->drifted)->toBe(0);
});

it('refuses apply without the dry-run digest and writes nothing', function (): void {
    [$root, $reply] = threadRepairTree();

    $refused = app(RepairService::class)->apply(threadRepairScope([$reply->getKey()]));
    $mismatch = app(RepairService::class)->apply(threadRepairScope([$reply->getKey()], str_repeat('0', 64)));

    expect($refused->outcome)->toBe(RepairOutcome::Refused)
        ->and($refused->reason)->toBe('digest_required')
        ->and($mismatch->reason)->toBe('digest_mismatch')
        ->and(threadRootOfRow($reply))->toBeNull();
});

it('corrects a stored root that is not the derived one and never touches a top-level row', function (): void {
    [$root, $reply, $nested, $top] = threadRepairTree();
    DB::table('chatom_messages')->where('id', $nested->getKey())->update(['thread_root_id' => $reply->getKey()]);
    DB::table('chatom_messages')->where('id', $top->getKey())->update(['thread_root_id' => $root->getKey()]);
    $ids = [$nested->getKey(), $top->getKey()];
    $preview = app(RepairService::class)->dryRun(threadRepairScope($ids));

    app(RepairService::class)->apply(threadRepairScope($ids, $preview->digest));

    expect($preview->drifted)->toBe(1)
        ->and(threadRootOfRow($nested))->toBe((string) $root->getKey())
        ->and(threadRootOfRow($top))->toBe((string) $root->getKey());
});

it('follows soft-deleted ancestors', function (): void {
    [$root, $reply, $nested] = threadRepairTree();
    $root->delete();
    $reply->delete();
    $preview = app(RepairService::class)->dryRun(threadRepairScope([$nested->getKey()]));

    app(RepairService::class)->apply(threadRepairScope([$nested->getKey()], $preview->digest));

    expect($preview->drifted)->toBe(1)
        ->and(threadRootOfRow($nested))->toBe((string) $root->getKey());
});

it('lists an underivable chain as unresolved and stops apply at it', function (string $break): void {
    [$root, $reply, $nested] = threadRepairTree();
    $other = threadRepairMessage(threadRepairChannel(), 1);
    match ($break) {
        'cycle' => DB::table('chatom_messages')->where('id', $root->getKey())->update(['parent_id' => $nested->getKey()]),
        'purged' => DB::table('chatom_messages')->where('id', $root->getKey())->delete(),
        'foreign' => DB::table('chatom_messages')->where('id', $reply->getKey())->update(['parent_id' => $other->getKey()]),
    };
    $sound = threadRepairMessage(threadRepairChannel(), 1);
    $soundReply = threadRepairMessage(Channel::query()->findOrFail($sound->channel_id), 2, $sound);
    $ids = [$soundReply->getKey(), $nested->getKey()];

    $preview = app(RepairService::class)->dryRun(threadRepairScope($ids));
    $applied = app(RepairService::class)->apply(threadRepairScope($ids, $preview->digest));

    expect($preview->reason)->toBe('thread_unresolved')
        ->and($preview->extra['unresolved'])->toBe([(string) $nested->getKey()])
        ->and($applied->outcome)->toBe(RepairOutcome::Refused)
        ->and($applied->reason)->toBe('thread_unresolved')
        ->and($applied->checkpoint)->toBe((string) $soundReply->getKey())
        ->and(threadRootOfRow($soundReply))->toBe((string) $sound->getKey())
        ->and(threadRootOfRow($nested))->toBeNull();
})->with(['cycle', 'purged', 'foreign']);

it('continues a chain deeper than the walk budget from the stored root of the last ancestor it reaches', function (): void {
    $channel = threadRepairChannel();
    $chain = [threadRepairMessage($channel, 1)];

    for ($depth = 1; $depth < 70; $depth++) {
        $chain[] = threadRepairMessage($channel, $depth + 1, $chain[$depth - 1]);
    }

    $ids = static fn (array $rows): array => array_map(static fn (Message $row): string => (string) $row->getKey(), $rows);
    $shallow = array_slice($chain, 1, 64);
    $deep = array_slice($chain, 65);
    $first = app(RepairService::class)->dryRun(threadRepairScope($ids([...$shallow, ...$deep])));
    $applied = app(RepairService::class)->apply(threadRepairScope($ids($shallow), app(RepairService::class)->dryRun(threadRepairScope($ids($shallow)))->digest));
    $second = app(RepairService::class)->dryRun(threadRepairScope($ids($deep)));
    app(RepairService::class)->apply(threadRepairScope($ids($deep), $second->digest));

    expect($first->reason)->toBe('thread_unresolved')
        ->and($first->extra['unresolved'])->toBe($ids($deep))
        ->and($first->drifted)->toBe(64)
        ->and($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and($second->reason)->toBeNull()
        ->and($second->drifted)->toBe(5)
        ->and(array_map(threadRootOfRow(...), [...$shallow, ...$deep]))->each->toBe((string) $chain[0]->getKey())
        ->and(app(RepairService::class)->dryRun(threadRepairScope($ids([...$shallow, ...$deep])))->drifted)->toBe(0);
});

it('refuses a cycle that closes right after the walk budget even when the last ancestor stores a root', function (): void {
    $channel = threadRepairChannel();
    $top = threadRepairMessage($channel, 1);
    $reply = threadRepairMessage($channel, 2);
    $chain = [$reply];

    for ($depth = 1; $depth <= 64; $depth++) {
        $chain[] = threadRepairMessage($channel, $depth + 2, $chain[$depth - 1]);
    }

    // chain[64] -> chain[63] -> ... -> chain[0] (the 64th ancestor, storing a valid root) -> chain[64]
    DB::table('chatom_messages')->where('id', $reply->getKey())->update(['parent_id' => $chain[64]->getKey(), 'thread_root_id' => $top->getKey()]);
    $preview = app(RepairService::class)->dryRun(threadRepairScope([$chain[64]->getKey()]));

    expect($preview->reason)->toBe('thread_unresolved')
        ->and($preview->extra['unresolved'])->toBe([(string) $chain[64]->getKey()]);
});

it('refuses an unknown message id on apply', function (): void {
    $missing = '0192f3a4-5b6c-7d8e-9f01-23456789abcd';
    $preview = app(RepairService::class)->dryRun(threadRepairScope([$missing]));

    expect($preview->drifted)->toBe(0)
        ->and(app(RepairService::class)->apply(threadRepairScope([$missing], $preview->digest))->reason)->toBe('unknown_id');
});

it('runs through chatom:repair PRJ-THREAD-ROOT', function (): void {
    [$root, $reply] = threadRepairTree();

    expect(Artisan::call('chatom:repair', ['projection' => 'PRJ-THREAD-ROOT', '--id' => [(string) $reply->getKey()], '--json' => true]))->toBe(0);
    $manifest = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['projection'])->toBe('PRJ-THREAD-ROOT')
        ->and($manifest['drifted'])->toBe(1)
        ->and(Artisan::call('chatom:repair', [
            'projection' => 'PRJ-THREAD-ROOT',
            '--id' => [(string) $reply->getKey()],
            '--digest' => $manifest['digest'],
            '--apply' => true,
        ]))->toBe(0)
        ->and(threadRootOfRow($reply))->toBe((string) $root->getKey());
});
