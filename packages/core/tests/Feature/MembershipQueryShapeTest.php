<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists an actor channel page with exists rather than an unbounded membership pluck (CH-107)', function (): void {
    $actor = 'bb010000-0000-4000-8000-000000000001';

    for ($i = 0; $i < 30; $i++) {
        $channel = Channel::query()->create([
            'type' => 'messaging',
            'created_by' => $actor,
            'last_message_at' => now()->addSeconds($i),
        ]);
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $actor,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    $trace = QueryProbe::capture(fn () => app(ChannelRepository::class)->paginateForUser(
        userId: $actor,
        limit: 10,
    ));

    expect($trace->sqlBlob())->toContain('exists')
        ->and($trace->count())->toBeLessThanOrEqual(2);
});

it('does not grow total-unread query count with memberships', function (): void {
    $actor = 'bb010000-0000-4000-8000-000000000002';
    $peer = 'bb010000-0000-4000-8000-000000000003';

    $seed = function (int $channels) use ($actor, $peer): void {
        for ($i = 0; $i < $channels; $i++) {
            $channel = Channel::query()->create([
                'type' => 'messaging',
                'created_by' => $peer,
                'last_message_at' => now(),
            ]);
            ChannelMember::query()->create([
                'channel_id' => $channel->getKey(),
                'user_id' => $actor,
                'channel_role' => MemberRole::Member,
                'joined_at' => now(),
                'notifications' => true,
            ]);
            Message::query()->create([
                'channel_id' => $channel->getKey(),
                'sender_id' => $peer,
                'type' => MessageType::Regular,
                'status' => MessageStatus::Sent,
                'body' => 'unread',
            ]);
        }
    };

    $seed(4);
    $small = QueryProbe::capture(fn () => app(ChannelRepository::class)->totalUnreadForUser($actor))->count();
    $seed(8);
    $large = QueryProbe::capture(fn () => app(ChannelRepository::class)->totalUnreadForUser($actor))->count();

    expect($small)->toBe(1)
        ->and($large)->toBe($small)
        ->and(app(ChannelRepository::class)->totalUnreadForUser($actor))->toBe(12);
});
