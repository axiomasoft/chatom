<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Models\Reaction;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function repairActor(): ActorRef
{
    return ActorRef::of(type: 'operator', id: 'ops-repair');
}

function repairService(): RepairService
{
    return app(RepairService::class);
}

/**
 * @param  list<string>  $ids
 */
function repairScope(ProjectionCode $projection, array $ids, ?string $digest = null, ?string $checkpoint = null): RepairScope
{
    return new RepairScope(
        spaceId: 'default',
        projection: $projection,
        ids: $ids,
        actor: repairActor(),
        checkpoint: $checkpoint,
        expectedDigest: $digest,
    );
}

function repairMessagingChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $memberIds[0],
        'member_count' => count($memberIds),
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

it('reports fractional reaction tallies as drift instead of truncating them into a clean summary', function (): void {
    $channel = repairMessagingChannel(['repair-reader']);
    $message = Message::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user',
        'sender_id' => 'repair-reader', 'type' => MessageType::Regular, 'status' => MessageStatus::Sent,
        'reaction_summary' => ['👍' => 1.9]]);
    Reaction::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => 'repair-reader', 'emoji' => '👍']);
    $scope = repairScope(ProjectionCode::Reaction, [(string) $message->getKey()]);
    expect(repairService()->dryRun($scope)->drifted)->toBe(1);
});

it('dry-runs member_count without writing projections and audits A24', function (): void {
    $channel = repairMessagingChannel([
        '11111111-1111-7111-8111-111111111111',
        '22222222-2222-7222-8222-222222222222',
    ]);
    DB::table('chatom_channels')->where('id', $channel->getKey())->update(['member_count' => 99]);

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) !== 1) {
            return;
        }

        if (str_contains(strtolower($query->sql), 'chatom_audit_records')) {
            return;
        }

        if (str_contains(strtolower($query->sql), 'chatom_outbox_deliveries') && in_array('core.audit', $query->bindings, true)) {
            return;
        }

        $writes[] = $query->sql;
    });

    $manifest = repairService()->dryRun(repairScope(
        ProjectionCode::MemberCount,
        [(string) $channel->getKey()],
    ));

    expect($manifest->outcome)->toBe(RepairOutcome::DryRun)
        ->and($manifest->drifted)->toBe(1)
        ->and($manifest->toArray()['schema'])->toBe(RepairManifest::SCHEMA)
        ->and($writes)->toBeEmpty()
        ->and((int) DB::table('chatom_channels')->where('id', $channel->getKey())->value('member_count'))->toBe(99);

    $audit = DB::table('chatom_audit_records')->sole();
    $target = json_decode((string) $audit->target, true, 512, JSON_THROW_ON_ERROR);

    expect($audit->action)->toBe(AuditAction::Repair->value)
        ->and($audit->outcome)->toBe(RepairOutcome::DryRun->value)
        ->and($target['projection'])->toBe(ProjectionCode::MemberCount->value)
        ->and($target['range_digest'])->toBe($manifest->digest)
        ->and($target['count'])->toBe('1')
        ->and($target)->not->toHaveKey('member_count')
        ->and($target)->not->toHaveKey('body');
});

it('applies member_count from live seats and catches up after a concurrent join', function (): void {
    $owner = '11111111-1111-7111-8111-111111111111';
    $member = '22222222-2222-7222-8222-222222222222';
    $late = '33333333-3333-7333-8333-333333333333';
    $channel = repairMessagingChannel([$owner, $member]);
    DB::table('chatom_channels')->where('id', $channel->getKey())->update(['member_count' => 0]);

    $preview = repairService()->dryRun(repairScope(
        ProjectionCode::MemberCount,
        [(string) $channel->getKey()],
    ));

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $late,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $applied = repairService()->apply(repairScope(
        ProjectionCode::MemberCount,
        [(string) $channel->getKey()],
        $preview->digest,
    ));

    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and((int) DB::table('chatom_channels')->where('id', $channel->getKey())->value('member_count'))->toBe(3)
        ->and(ChannelMember::query()->where('channel_id', $channel->getKey())->count())->toBe(3);
});

it('resumes member_count from a checkpoint and refuses verify-only position', function (): void {
    $first = repairMessagingChannel(['aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa']);
    $second = repairMessagingChannel(['bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb']);
    DB::table('chatom_channels')->whereIn('id', [$first->getKey(), $second->getKey()])->update(['member_count' => 0]);

    $ids = [(string) $first->getKey(), (string) $second->getKey()];
    $preview = repairService()->dryRun(repairScope(ProjectionCode::MemberCount, $ids));
    $applied = repairService()->apply(repairScope(
        ProjectionCode::MemberCount,
        $ids,
        $preview->digest,
        (string) $first->getKey(),
    ));

    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and((int) DB::table('chatom_channels')->where('id', $first->getKey())->value('member_count'))->toBe(0)
        ->and((int) DB::table('chatom_channels')->where('id', $second->getKey())->value('member_count'))->toBe(1);

    $position = repairService()->apply(repairScope(
        ProjectionCode::Position,
        [(string) $first->getKey()],
        RepairManifest::digestFor('default', ProjectionCode::Position, [(string) $first->getKey()]),
    ));

    expect($position->outcome)->toBe(RepairOutcome::Refused)
        ->and($position->reason)->toBe('verify_only');
});

it('refuses a resume checkpoint outside the approved range', function (): void {
    $channel = repairMessagingChannel(['aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa']);
    DB::table('chatom_channels')->where('id', $channel->getKey())->update(['member_count' => 99]);
    $id = (string) $channel->getKey();
    $preview = repairService()->dryRun(repairScope(ProjectionCode::MemberCount, [$id]));

    $result = repairService()->apply(repairScope(
        ProjectionCode::MemberCount,
        [$id],
        $preview->digest,
        'not-in-range',
    ));

    expect($result->outcome)->toBe(RepairOutcome::Refused)
        ->and($result->reason)->toBe('unknown_checkpoint')
        ->and((int) DB::table('chatom_channels')->where('id', $id)->value('member_count'))->toBe(99);
});

it('rebuilds reaction, activity, unread and public-read without moving the mark', function (): void {
    $reader = '11111111-1111-7111-8111-111111111111';
    $sender = '22222222-2222-7222-8222-222222222222';
    $channel = repairMessagingChannel([$reader, $sender]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $sender,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'hello',
        'silent' => false,
        'position' => 4,
        'position_source' => PositionSource::Commit,
        'reaction_summary' => ['x' => 9],
    ]);
    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => $reader,
        'emoji' => '👍',
    ]);
    DB::table('chatom_channels')->where('id', $channel->getKey())->update([
        'last_message_id' => null,
        'last_message_at' => null,
    ]);
    DB::table('chatom_members')->where('channel_id', $channel->getKey())->where('actor_id', $reader)->update([
        'last_read_position' => 1,
    ]);

    $id = (string) $channel->getKey();
    $messageId = (string) $message->getKey();

    $reaction = repairService()->dryRun(repairScope(ProjectionCode::Reaction, [$messageId]));
    expect(repairService()->apply(repairScope(ProjectionCode::Reaction, [$messageId], $reaction->digest))->outcome)
        ->toBe(RepairOutcome::Applied)
        ->and($message->fresh()->reaction_summary)->toBe(['👍' => 1]);

    $activity = repairService()->dryRun(repairScope(ProjectionCode::Activity, [$id]));
    expect(repairService()->apply(repairScope(ProjectionCode::Activity, [$id], $activity->digest))->outcome)
        ->toBe(RepairOutcome::Applied)
        ->and((string) DB::table('chatom_channels')->where('id', $id)->value('last_message_id'))->toBe($messageId);

    $mark = DB::table('chatom_members')->where('channel_id', $id)->where('actor_id', $reader)->first();
    expect((int) $mark->last_read_position)->toBe(1);

    $public = repairService()->dryRun(repairScope(ProjectionCode::PublicRead, [$id]));
    expect(repairService()->apply(repairScope(ProjectionCode::PublicRead, [$id], $public->digest))->outcome)
        ->toBe(RepairOutcome::Applied)
        ->and((int) DB::table('chatom_members')->where('channel_id', $id)->where('actor_id', $reader)->value('last_read_position'))->toBe(1);
});

it('rebuilds the activity of a channel whose stream shows nothing as created, not as never active', function (): void {
    $channel = repairMessagingChannel(['11111111-1111-7111-8111-111111111111']);
    $id = (string) $channel->getKey();
    DB::table('chatom_channels')->where('id', $id)->update(['last_message_id' => null, 'last_message_at' => null]);

    $activity = repairService()->dryRun(repairScope(ProjectionCode::Activity, [$id]));
    expect($activity->drifted)->toBe(1);
    repairService()->apply(repairScope(ProjectionCode::Activity, [$id], $activity->digest));

    expect(repairService()->dryRun(repairScope(ProjectionCode::Activity, [$id]))->drifted)->toBe(0)
        ->and(DB::table('chatom_channels')->where('id', $id)->value('last_message_at'))
        ->toBe(DB::table('chatom_channels')->where('id', $id)->value('created_at'));
});

it('prints a dry-run manifest as JSON and refuses an apply whose digest is missing', function (): void {
    expect(Artisan::call('chatom:repair', [
        'projection' => ProjectionCode::MemberCount->value,
        '--space' => 'default',
        '--id' => [fakeId('missing-id')],
        '--json' => true,
    ]))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['schema'])->toBe(RepairManifest::SCHEMA)
        ->and($payload['outcome'])->toBe(RepairOutcome::DryRun->value);

    expect(Artisan::call('chatom:repair', [
        'projection' => ProjectionCode::MemberCount->value,
        '--id' => [fakeId('missing-id')],
        '--apply' => true,
        '--json' => true,
    ]))->toBe(1);

    expect(json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['reason'])->toBe('digest_required');
});

it('refuses a run without ids instead of reporting zero checked', function (bool $apply): void {
    expect(Artisan::call('chatom:repair', array_filter([
        'projection' => ProjectionCode::MemberCount->value,
        '--apply' => $apply,
    ])))->toBe(2)
        ->and(Artisan::output())->toContain('--id');
})->with(['dry-run' => false, 'apply' => true]);

it('refuses an empty range on the service dry-run as well as on apply', function (): void {
    expect(repairService()->dryRun(repairScope(ProjectionCode::MemberCount, []))->reason)->toBe('empty_range')
        ->and(repairService()->apply(repairScope(ProjectionCode::MemberCount, [], 'x'))->reason)->toBe('empty_range');
});

it('prints a human summary with the digest and the apply command when it finds drift', function (): void {
    $channel = repairMessagingChannel(['33333333-3333-7333-8333-333333333333']);
    $id = (string) $channel->getKey();
    DB::table('chatom_channels')->where('id', $id)->update(['member_count' => 42]);

    expect(Artisan::call('chatom:repair', ['projection' => ProjectionCode::MemberCount->value, '--id' => [$id]]))->toBe(0);
    $output = Artisan::output();
    $digest = repairService()->dryRun(repairScope(ProjectionCode::MemberCount, [$id]))->digest;

    expect($output)->toContain('1 id(s) checked, 1 drifted')
        ->and($output)->toContain($digest)
        ->and($output)->toContain("--id='{$id}' --digest={$digest} --apply");
});

it('rejects an unknown projection and lists the known ones', function (): void {
    expect(Artisan::call('chatom:repair', ['projection' => 'PRJ-NOPE', '--id' => ['1']]))->toBe(2)
        ->and(Artisan::output())->toContain(ProjectionCode::MemberCount->value);
});

it('rejects the projection of a plugin that is not installed', function (): void {
    expect(Artisan::call('chatom:repair', ['projection' => 'PRJ-FORUM-VOTE', '--id' => ['1']]))->toBe(2)
        ->and(Artisan::output())->toContain('Unknown projection')->not->toContain('PRJ-FORUM');
});
