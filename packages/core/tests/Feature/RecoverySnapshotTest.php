<?php

declare(strict_types=1);

use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

it('replaces a bounded window and keeps history, read mark, and checkpoint distinct', function (): void {
    $actor = recoveryActor('11111111-1111-7111-8111-111111111111');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $service = app(MessageService::class);

    foreach (['one', 'two', 'three'] as $body) {
        $service->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $actor,
            body: $body,
        ));
    }

    ChannelMember::query()->where('actor_id', $actor->getChatomId())->update(['last_read_position' => 1]);

    $snapshot = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey(), messageLimit: 2),
    );

    expect($snapshot['disposition'])->toBe('replace')
        ->and($snapshot['messages'])->toHaveCount(2)
        ->and($snapshot['history_continuation'])->not->toBeNull()
        ->and($snapshot['checkpoint'])->not->toBe($snapshot['history_continuation'])
        ->and($snapshot['viewer']['last_read_position'])->toBe(1)
        ->and($snapshot['core_only'])->toBeTrue()
        ->and($snapshot['replacement'])->toContain('messages', 'viewer');
});

it('clears local state when membership is revoked or the channel is deleted', function (): void {
    $actor = recoveryActor('22222222-2222-7222-8222-222222222222');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'secret',
    ));

    ChannelMember::query()->where('actor_id', $actor->getChatomId())->update(['left_at' => now()]);

    $revoked = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($revoked['disposition'])->toBe('clear')
        ->and($revoked['reason'])->toBe('not_member')
        ->and($revoked['messages'])->toBe([])
        ->and($revoked['replacement'])->toContain('messages');

    ChannelMember::query()->where('actor_id', $actor->getChatomId())->update(['left_at' => null]);
    $channel->delete();

    $deleted = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($deleted['disposition'])->toBe('clear')
        ->and($deleted['reason'])->toBe('not_found')
        ->and($deleted['messages'])->toBe([]);
});

it('rejects a foreign space and a stale or wrong checkpoint without incremental replay', function (): void {
    Carbon::setTestNow('2026-09-24 12:00:00');
    $actor = recoveryActor('33333333-3333-7333-8333-333333333333');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $context = recoveryContext($actor, (string) $channel->getKey());

    $foreign = new OperationSnapshot(
        operationId: 'recovery.snapshot',
        spaceId: 'other-space',
        connection: $context->connection,
        actor: $actor,
        channelId: (string) $channel->getKey(),
        capabilities: [],
    );

    $cross = app(RecoveryService::class)->snapshot(
        $foreign,
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($cross['disposition'])->toBe('clear')
        ->and($cross['reason'])->toBeIn(['cross_space', 'connection_mismatch'])
        ->and($cross['messages'])->toBe([]);

    $expired = app(RecoveryService::class)->snapshot($context, new RecoveryRequest(
        channelId: (string) $channel->getKey(),
        presentedCheckpoint: 'chatom-recovery.v1.default.'.$channel->getKey().'.'.(now()->getTimestamp() - 5000),
    ));
    $mismatch = app(RecoveryService::class)->snapshot($context, new RecoveryRequest(
        channelId: (string) $channel->getKey(),
        presentedCheckpoint: 'chatom-recovery.v0.default.'.$channel->getKey().'.'.now()->getTimestamp(),
    ));

    expect($expired['checkpoint_verdict'])->toBe('expired')
        ->and($expired['disposition'])->toBe('replace')
        ->and($mismatch['checkpoint_verdict'])->toBe('version_mismatch')
        ->and($mismatch['history_continuation'])->not->toBe($mismatch['checkpoint']);
});
