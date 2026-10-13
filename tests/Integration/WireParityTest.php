<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Tests\Fixtures\Spaces\ThreadedDefaultSpace;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One committed state, three wire forms (O2.7): the PHP MessageView, the REST resource and the realtime payload tell the
 * same thing about the message wherever they speak of the same field.
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('tells the same message through the PHP view, the REST resource and the realtime event', function (): void {
    $world = new GoldenWorld($this);
    $sent = $world->request('chatom.messages.store', ['channel' => $world->channel], ['body' => 'Parity body', 'client_message_id' => 'parity-1'])->assertCreated();
    $id = $sent->json('data.id');

    $rest = $world->request('chatom.messages.show', ['message' => $id])->assertOk()->json('data');
    $view = app(Messages::class)->find(new FindMessage(MessageId::from($id)));
    $resource = json_decode((string) json_encode(MessageResource::make($view)->resolve(Request::create('/'))), true, flags: JSON_THROW_ON_ERROR);
    $event = collect($world->broadcast->events['chatom.message.created'])->first(static fn (array $payload): bool => ($payload['data']['id'] ?? null) === $id);

    expect($event)->not->toBeNull();

    foreach (['id', 'channel_id', 'sender', 'type', 'body', 'client_message_id'] as $field) {
        expect($rest[$field])->toEqual($resource[$field], "REST and view differ on {$field}")
            ->and($event['data'][$field])->toEqual($rest[$field], "realtime and REST differ on {$field}");
    }
    expect($event['chatomposition'])->toBe($rest['position'])
        ->and($event['chatomrevision'])->toBe($rest['revision'])
        ->and($view->position)->toBe($rest['position'])
        ->and($view->revision)->toBe($rest['revision'])
        ->and($view->parent)->toBeNull()
        ->and($rest['parent_id'])->toBeNull()
        ->and($rest['thread_root_id'])->toBeNull()
        ->and($view->threadRoot)->toBeNull();
});

it('carries the thread root of a reply in the view and the resource, and none on a top-level message', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
    $sender = new class implements Actor
    {
        public function getChatomId(): string
        {
            return '5d6c1b8e-3f0a-7c21-9e44-0a1b2c3d4e5f';
        }

        public function getChatomName(): string
        {
            return 'Threader';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
    $channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => $sender->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner, 'joined_at' => now(), 'notifications' => true,
    ]);
    $send = static fn (string $body, ?string $parent = null) => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: $sender, body: $body, parentId: $parent,
    ));
    $root = $send('root');
    $reply = $send('reply', (string) $root->getKey());
    $nested = $send('nested', (string) $reply->getKey());
    $wire = static fn (object $message): array => json_decode((string) json_encode(
        MessageResource::make(app(Messages::class)->find(new FindMessage(MessageId::from((string) $message->getKey()))))->resolve(Request::create('/')),
    ), true, flags: JSON_THROW_ON_ERROR);

    expect($wire($root)['thread_root_id'])->toBeNull()
        ->and($wire($reply)['thread_root_id'])->toBe((string) $root->getKey())
        ->and($wire($reply)['parent_id'])->toBe((string) $root->getKey())
        ->and($wire($nested)['thread_root_id'])->toBe((string) $root->getKey())
        ->and(app(Messages::class)->find(new FindMessage(MessageId::from((string) $nested->getKey())))->threadRoot?->value)->toBe((string) $root->getKey());
});
