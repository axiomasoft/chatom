<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Data\RecoveryNotice;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RecoveryConvergence;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

it('drops older, duplicate, and reordered notices and keeps a newer edit or delete', function (): void {
    $actor = recoveryActor('88888888-8888-7888-8888-888888888888');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'current',
    ));
    $message->forceFill(['body' => 'current', 'revision' => 3])->save();

    $snapshot = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    $projected = app(RecoveryConvergence::class)->project($snapshot, [
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 2, fields: ['body' => 'stale']),
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 3, fields: ['body' => 'duplicate']),
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 4, fields: ['body' => 'newer']),
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 3, fields: ['body' => 'reordered-old']),
    ]);

    expect($projected['messages'][0]['body'])->toBe('newer')
        ->and($projected['messages'][0]['revision'])->toBe(4);

    $deleted = app(RecoveryConvergence::class)->project($snapshot, [
        new RecoveryNotice('message.deleted', (string) $message->getKey(), revision: 2),
        new RecoveryNotice('message.deleted', (string) $message->getKey(), revision: 5),
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 4, fields: ['body' => 'restored']),
    ]);

    expect($deleted['messages'][0]['deleted'])->toBeTrue()
        ->and($deleted['messages'][0]['body'])->toBeNull()
        ->and($deleted['messages'][0]['revision'])->toBe(5);
});

it('ignores a buffered create already inside the snapshot window and applies one after it', function (): void {
    $actor = recoveryActor('99999999-9999-7999-8999-999999999999');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'in window',
    ));

    $snapshot = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    $projected = app(RecoveryConvergence::class)->project($snapshot, [
        new RecoveryNotice('message.sent', (string) $message->getKey(), revision: 1, position: 1, fields: ['body' => 'replayed']),
        new RecoveryNotice('message.sent', 'after', revision: 1, position: ((int) $snapshot['high_position']) + 1, fields: ['body' => 'later']),
        new RecoveryNotice('presence.changed', 'socket', revision: 9),
        new RecoveryNotice('typing.started', 'socket'),
    ]);

    $bodies = array_column($projected['messages'], 'body');

    expect($bodies)->toContain('in window', 'later')
        ->and($bodies)->not->toContain('replayed');
});

it('refetch equals the converged projection after a missed delete', function (): void {
    $actor = recoveryActor('aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'gone',
    ));
    $message->delete();

    $snapshot = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );
    $converged = app(RecoveryConvergence::class)->project($snapshot, [
        new RecoveryNotice('message.edited', (string) $message->getKey(), revision: 1, fields: ['body' => 'stale body']),
    ]);
    $refetch = app(RecoveryService::class)->snapshot(
        recoveryContext($actor, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($converged['messages'])->toBe($refetch['messages'])
        ->and($converged['messages'][0]['body'])->toBeNull();
});
