<?php

declare(strict_types=1);

use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\EditMessageData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Events\Channels\ChannelArchived;
use Chatom\Events\Channels\ChannelUpdated;
use Chatom\Events\Messages\MessageDeleted;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelTransitionException;
use Chatom\Exceptions\Messages\MessageTransitionException;
use Chatom\Http\UserResolution\IdChatable;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Services\Channels\ChannelService;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('linearizes channel changes, ignores repeated intent and rejects stale revisions', function (): void {
    Event::fake([ChannelUpdated::class, ChannelArchived::class]);
    $actor = new IdChatable('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $service = app(ChannelService::class);
    $channel = $service->create(new CreateChannelData(type: 'messaging', createdBy: $actor->getChatomId(), name: 'Before'));

    $same = $service->update($channel, ['name' => 'Before'], $actor, 1);
    expect($same->revision)->toBe(1);
    Event::assertNotDispatched(ChannelUpdated::class);

    $changed = $service->update($channel, ['name' => 'After'], $actor, 1);
    expect($changed->revision)->toBe(2);
    Event::assertDispatchedTimes(ChannelUpdated::class, 1);

    expect(fn () => $service->update($channel, ['name' => 'Stale'], $actor, 1))
        ->toThrow(ChannelTransitionException::class, 'stale_revision');
    expect($channel->fresh()->name)->toBe('After');

    $archived = $service->archive($changed, $actor, 2);
    expect($archived->revision)->toBe(3);
    $sameArchive = $service->archive($changed, $actor, 3);
    expect($sameArchive->revision)->toBe(3);
    Event::assertDispatchedTimes(ChannelArchived::class, 1);

    $service->delete($channel, $actor, 3);
    $service->delete($channel, $actor, 3);
    expect($channel->revision)->toBe(4)
        ->and($channel->trashed())->toBeTrue();
});

it('rechecks the actor after loading a channel or message for mutation', function (): void {
    $actor = new IdChatable('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $channels = app(ChannelService::class);
    $messages = app(MessageService::class);
    $channel = $channels->create(new CreateChannelData(type: 'messaging', createdBy: $actor->getChatomId()));
    $message = $messages->send(new SendMessageData(channelId: (string) $channel->getKey(), sender: $actor, body: 'original'));

    ChannelMember::query()->where('channel_id', $channel->getKey())->where('user_id', $actor->getChatomId())->update(['left_at' => now()]);

    expect(fn () => $channels->update($channel, ['name' => 'denied'], $actor, 1))
        ->toThrow(ActionNotAllowedException::class);
    expect(fn () => $messages->edit($message, EditMessageData::forMessage($message, body: 'denied'), $actor))
        ->toThrow(ActionNotAllowedException::class);
    expect(fn () => $messages->delete($message, $actor, DeleteScope::Everyone, 1))
        ->toThrow(ActionNotAllowedException::class);
    expect($message->fresh()->body)->toBe('original')
        ->and($channel->fresh()->name)->toBeNull();
});

it('deletes a message once and rejects an edit based on an old revision', function (): void {
    Event::fake([MessageDeleted::class]);
    $actor = new IdChatable('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $channel = app(ChannelService::class)->create(new CreateChannelData(type: 'messaging', createdBy: $actor->getChatomId()));
    $service = app(MessageService::class);
    $message = $service->send(new SendMessageData(channelId: (string) $channel->getKey(), sender: $actor, body: 'secret'));

    $service->delete($message, $actor, DeleteScope::Everyone, 1);
    $service->delete($message, $actor, DeleteScope::Everyone, 1);

    $stored = Message::withTrashed()->findOrFail($message->getKey());
    expect($stored->revision)->toBe(2)
        ->and($stored->body)->toBeNull()
        ->and($stored->content)->toBeNull();
    Event::assertDispatchedTimes(MessageDeleted::class, 1);

    expect(fn () => $service->edit($message, EditMessageData::forMessage($message, body: 'resurrect'), $actor))
        ->toThrow(MessageTransitionException::class);
});
