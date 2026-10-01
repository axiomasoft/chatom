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
            'user_type' => 'user', 'user_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
            'unread_count' => 0,
        ]);
    }

    return $channel;
}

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
        'user_type' => 'user', 'user_id' => $late,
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
        'user_type' => 'user', 'user_id' => $reader,
        'emoji' => '👍',
    ]);
    DB::table('chatom_channels')->where('id', $channel->getKey())->update([
        'last_message_id' => null,
        'last_message_at' => null,
    ]);
    DB::table('chatom_members')->where('channel_id', $channel->getKey())->where('user_id', $reader)->update([
        'unread_count' => 0,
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

    $unread = repairService()->dryRun(repairScope(ProjectionCode::Unread, [$id]));
    expect(repairService()->apply(repairScope(ProjectionCode::Unread, [$id], $unread->digest))->outcome)
        ->toBe(RepairOutcome::Applied);

    $mark = DB::table('chatom_members')->where('channel_id', $id)->where('user_id', $reader)->first();
    expect((int) $mark->unread_count)->toBe(1)
        ->and((int) $mark->last_read_position)->toBe(1);

    $public = repairService()->dryRun(repairScope(ProjectionCode::PublicRead, [$id]));
    expect(repairService()->apply(repairScope(ProjectionCode::PublicRead, [$id], $public->digest))->outcome)
        ->toBe(RepairOutcome::Applied)
        ->and((int) DB::table('chatom_members')->where('channel_id', $id)->where('user_id', $reader)->value('last_read_position'))->toBe(1);
});

it('prints a dry-run manifest from artisan and refuses an empty apply', function (): void {
    expect(Artisan::call('chatom:repair', [
        'projection' => ProjectionCode::MemberCount->value,
        '--space' => 'default',
        '--id' => [fakeId('missing-id')],
    ]))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['schema'])->toBe(RepairManifest::SCHEMA)
        ->and($payload['outcome'])->toBe(RepairOutcome::DryRun->value);

    expect(Artisan::call('chatom:repair', [
        'projection' => ProjectionCode::MemberCount->value,
        '--apply' => true,
        '--digest' => $payload['digest'],
    ]))->toBe(1);

    $refused = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($refused['reason'])->toBe('empty_range');
});
