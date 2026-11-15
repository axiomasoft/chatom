<?php

declare(strict_types=1);

use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

it('checks authorization at snapshot time and omits hidden or deleted bodies', function (): void {
    $member = recoveryActor('44444444-4444-7444-8444-444444444444');
    $outsider = recoveryActor('55555555-5555-7555-8555-555555555555');
    $channel = recoveryChannel([(string) $member->getChatomId()]);
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $member,
        body: 'visible',
    ));

    $denied = app(RecoveryService::class)->snapshot(
        recoveryContext($outsider, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($denied['disposition'])->toBe('clear')
        ->and($denied['reason'])->toBe('not_member');

    $message->delete();

    $tombstone = app(RecoveryService::class)->snapshot(
        recoveryContext($member, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    expect($tombstone['messages'][0]['deleted'])->toBeTrue()
        ->and($tombstone['messages'][0]['body'])->toBeNull()
        ->and($tombstone['messages'][0]['revision'])->toBeGreaterThanOrEqual(1);
});

it('returns the same canonical messages to two devices and a private read mark to each', function (): void {
    $first = recoveryActor('66666666-6666-7666-8666-666666666666');
    $second = recoveryActor('77777777-7777-7777-8777-777777777777');
    $channel = recoveryChannel([(string) $first->getChatomId(), (string) $second->getChatomId()]);
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $first,
        body: 'shared',
    ));

    ChannelMember::query()->where('actor_id', $first->getChatomId())->update(['last_read_position' => 1]);
    ChannelMember::query()->where('actor_id', $second->getChatomId())->update(['last_read_position' => null]);

    $left = app(RecoveryService::class)->snapshot(
        recoveryContext($first, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );
    $right = app(RecoveryService::class)->snapshot(
        recoveryContext($second, (string) $channel->getKey()),
        new RecoveryRequest(channelId: (string) $channel->getKey()),
    );

    $shared = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['viewer_state' => true]), $rows);
    expect($shared($left['messages']))->toBe($shared($right['messages']))
        ->and($left['messages'][0]['viewer_state']['capabilities']['can_edit'])->toBeTrue()
        ->and($right['messages'][0]['viewer_state']['capabilities']['can_edit'])->toBeFalse()
        ->and($left['viewer']['last_read_position'])->toBe(1)
        ->and($right['viewer']['last_read_position'])->toBeNull()
        ->and($left['checkpoint'])->not->toBe($left['viewer']['last_read_position']);
});
