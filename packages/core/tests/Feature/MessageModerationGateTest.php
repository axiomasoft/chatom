<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Pins the message moderation gate the forum slice requires (Slice forum-0-scaffold,
 * criterion 3): a hidden/pending status value exists and is usable as a moderation
 * gate, WITHOUT renaming or removing any pre-existing status, and the visible/sent
 * default is unchanged. The gate is additive and inert in core — nothing assigns it
 * automatically; a moderation flow (axiomasoft/chatom-forum) opts in.
 */
uses(RefreshDatabase::class);

it('exposes additive Pending and Hidden moderation-gate statuses', function (): void {
    expect(MessageStatus::Pending->value)->toBe('pending')
        ->and(MessageStatus::Hidden->value)->toBe('hidden');
});

it('keeps every pre-existing message status intact (none renamed or removed)', function (): void {
    // The original four delivery statuses must still exist with their original values.
    expect(MessageStatus::Sending->value)->toBe('sending')
        ->and(MessageStatus::Sent->value)->toBe('sent')
        ->and(MessageStatus::Delivered->value)->toBe('delivered')
        ->and(MessageStatus::Read->value)->toBe('read');

    // The enum is exactly the original four plus the two additive gate cases.
    $values = array_map(
        static fn (MessageStatus $status): string => $status->value,
        MessageStatus::cases(),
    );

    expect($values)->toEqualCanonicalizing([
        'sending', 'sent', 'delivered', 'read', 'pending', 'hidden',
    ]);
});

it('marks Pending and Hidden as hidden-from-stream and the rest as visible', function (): void {
    expect(MessageStatus::Pending->isHiddenFromStream())->toBeTrue()
        ->and(MessageStatus::Hidden->isHiddenFromStream())->toBeTrue()
        ->and(MessageStatus::Sent->isHiddenFromStream())->toBeFalse()
        ->and(MessageStatus::Sending->isHiddenFromStream())->toBeFalse()
        ->and(MessageStatus::Delivered->isHiddenFromStream())->toBeFalse()
        ->and(MessageStatus::Read->isHiddenFromStream())->toBeFalse();
});

it('persists a message under the Hidden gate status without altering the default', function (): void {
    $channel = Channel::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    // A visible message keeps the Sent default.
    $visible = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
    ]);

    // A moderated message can be written under the gate value.
    $hidden = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 2,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => '2a2a6eea-b75d-a7e4-9511-6eed614c74c9',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Hidden,
    ]);

    expect($visible->fresh()->status)->toBe(MessageStatus::Sent)
        ->and($hidden->fresh()->status)->toBe(MessageStatus::Hidden)
        ->and($hidden->fresh()->status->isHiddenFromStream())->toBeTrue();
});
