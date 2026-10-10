<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Notifications\Data\PushNotificationData;

/**
 * Minimal Actor test double — the send pipeline takes a member object,
 * not an id, so any model that implements the contract resolves uniformly.
 */
function makeActor(string|int $id = 'a6048cbd-ca02-ecd4-9376-1171122c6735', string $name = 'Alice', ?string $avatar = null): Actor
{
    return new class($id, $name, $avatar) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
            private readonly ?string $avatar,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return $this->avatar;
        }
    };
}

it('builds SendMessageInput from named arguments and applies defaults', function (): void {
    $sender = makeActor();

    $data = new SendMessageInput(
        channelId: 'ch-1',
        sender: $sender,
        body: 'hello',
    );

    expect($data->channelId)->toBe('ch-1')
        ->and($data->sender)->toBe($sender)
        ->and($data->body)->toBe('hello')
        ->and($data->type)->toBe(MessageType::Regular)
        ->and($data->space)->toBeNull()
        ->and($data->replyToId)->toBeNull()
        ->and($data->parentId)->toBeNull()
        ->and(($data->contributions['attachments'] ?? []))->toBe([])
        ->and($data->extraData)->toBe([])
        ->and($data->clientMessageId)->toBeNull()
        ->and($data->mentions)->toBe([])
        ->and($data->silent)->toBeFalse();
});

it('keeps every explicit value passed to SendMessageInput', function (): void {
    $sender = makeActor(id: 7, name: 'Bot');
    $attachment = new AttachmentData(type: AttachmentType::Image, url: 'https://cdn/x.png', sizeBytes: 10);

    $data = new SendMessageInput(
        channelId: 'ch-9',
        sender: $sender,
        body: 'payload',
        type: MessageType::System,
        space: 'support',
        replyToId: 'm-1',
        parentId: 'm-0',
        contributions: ['attachments' => [$attachment]],
        extraData: ['k' => 'v'],
        clientMessageId: 'client-uuid',
        mentions: [ActorRef::of('user', 'u-2'), ActorRef::of('bot', '5')],
        silent: true,
    );

    expect($data->type)->toBe(MessageType::System)
        ->and($data->space)->toBe('support')
        ->and($data->replyToId)->toBe('m-1')
        ->and($data->parentId)->toBe('m-0')
        ->and(($data->contributions['attachments'] ?? []))->toBe([$attachment])
        ->and($data->extraData)->toBe(['k' => 'v'])
        ->and($data->clientMessageId)->toBe('client-uuid')
        ->and($data->mentions)->toEqual([ActorRef::of('user', 'u-2'), ActorRef::of('bot', '5')])
        ->and($data->silent)->toBeTrue();
});

it('builds AttachmentData from named arguments with defaults', function (): void {
    $data = new AttachmentData(
        type: AttachmentType::Document,
        url: 'https://cdn/file.pdf',
        sizeBytes: 2048,
    );

    expect($data->type)->toBe(AttachmentType::Document)
        ->and($data->url)->toBe('https://cdn/file.pdf')
        ->and($data->sizeBytes)->toBe(2048)
        ->and($data->name)->toBeNull()
        ->and($data->meta)->toBe([]);
});

it('maps a snake_case array through AttachmentData::from', function (): void {
    $data = AttachmentData::from([
        'type' => 'voice',
        'url' => 'https://cdn/a.ogg',
        'size_bytes' => 4096,
        'name' => 'memo.ogg',
        'meta' => ['duration' => 12],
    ]);

    expect($data->type)->toBe(AttachmentType::Voice)
        ->and($data->url)->toBe('https://cdn/a.ogg')
        ->and($data->sizeBytes)->toBe(4096)
        ->and($data->name)->toBe('memo.ogg')
        ->and($data->meta)->toBe(['duration' => 12]);
});

it('accepts an AttachmentType instance and camelCase size in AttachmentData::from', function (): void {
    $data = AttachmentData::from([
        'type' => AttachmentType::Video,
        'url' => 'https://cdn/clip.mp4',
        'sizeBytes' => 8192,
    ]);

    expect($data->type)->toBe(AttachmentType::Video)
        ->and($data->sizeBytes)->toBe(8192)
        ->and($data->name)->toBeNull()
        ->and($data->meta)->toBe([]);
});

it('builds CreateChannelInput from named arguments with defaults', function (): void {
    $data = new CreateChannelInput(
        type: 'direct',
        createdBy: ActorRef::of('user', 'a6048cbd-ca02-ecd4-9376-1171122c6735'),
    );

    expect($data->type)->toBe('direct')
        ->and($data->createdBy->id)->toBe('a6048cbd-ca02-ecd4-9376-1171122c6735')
        ->and($data->space)->toBeNull()
        ->and($data->name)->toBeNull()
        ->and($data->memberIds)->toBe([])
        ->and($data->extraData)->toBe([])
        ->and($data->settings)->toBe([]);
});

it('keeps every explicit value passed to CreateChannelInput', function (): void {
    $data = new CreateChannelInput(
        type: 'group',
        createdBy: ActorRef::of('user', 42),
        space: 'crm',
        name: 'Sales',
        memberIds: [ActorRef::of('user', 'u-2'), ActorRef::of('user', 3)],
        extraData: ['topic' => 'q3'],
        settings: ['max' => 100],
    );

    expect($data->createdBy->id)->toBe('42')
        ->and($data->space)->toBe('crm')
        ->and($data->name)->toBe('Sales')
        ->and($data->memberIds)->toEqual([ActorRef::of('user', 'u-2'), ActorRef::of('user', 3)])
        ->and($data->extraData)->toBe(['topic' => 'q3'])
        ->and($data->settings)->toBe(['max' => 100]);
});

it('builds EditMessageInput from named arguments with default null extra data', function (): void {
    $data = new EditMessageInput(body: 'edited');

    expect($data->body)->toBe('edited')
        ->and($data->extraData)->toBeNull();
});

it('maps snake_case extra_data through EditMessageInput::from', function (): void {
    $data = EditMessageInput::from([
        'body' => 'edited',
        'extra_data' => ['edited' => true],
    ]);

    expect($data->body)->toBe('edited')
        ->and($data->extraData)->toBe(['edited' => true]);
});

it('maps camelCase extraData through EditMessageInput::from', function (): void {
    $data = EditMessageInput::from([
        'body' => 'edited',
        'extraData' => ['edited' => true],
    ]);

    expect($data->extraData)->toBe(['edited' => true]);
});

it('leaves extra data null when EditMessageInput::from omits it', function (): void {
    $data = EditMessageInput::from(['body' => 'edited']);

    expect($data->body)->toBe('edited')
        ->and($data->extraData)->toBeNull();
});

it('builds PushNotificationData from named arguments with default data', function (): void {
    $data = new PushNotificationData(title: 'Hi', body: 'New message');

    expect($data->title)->toBe('Hi')
        ->and($data->body)->toBe('New message')
        ->and($data->data)->toBe([]);
});

it('maps an array through PushNotificationData::from', function (): void {
    $data = PushNotificationData::from([
        'title' => 'Hi',
        'body' => 'New message',
        'data' => ['channel_id' => 'ch-1'],
    ]);

    expect($data->title)->toBe('Hi')
        ->and($data->body)->toBe('New message')
        ->and($data->data)->toBe(['channel_id' => 'ch-1']);
});

it('defaults custom data to empty array in PushNotificationData::from', function (): void {
    $data = PushNotificationData::from([
        'title' => 'Hi',
        'body' => 'New message',
    ]);

    expect($data->data)->toBe([]);
});

it('builds QueryChannelsInput from named arguments with defaults', function (): void {
    $data = new QueryChannelsInput;

    expect($data->type)->toBeNull()
        ->and($data->space)->toBeNull()
        ->and($data->includeArchived)->toBeFalse()
        ->and($data->cursor)->toBeNull()
        ->and($data->limit)->toBe(50);
});

it('keeps every explicit value passed to QueryChannelsInput', function (): void {
    $data = new QueryChannelsInput(
        type: 'group',
        space: 'crm',
        includeArchived: true,
        cursor: 'eyJpZCI6MX0',
        limit: 25,
    );

    expect($data->type)->toBe('group')
        ->and($data->space)->toBe('crm')
        ->and($data->includeArchived)->toBeTrue()
        ->and($data->cursor)->toBe('eyJpZCI6MX0')
        ->and($data->limit)->toBe(25);
});

it('rejects malformed attachment metadata before constructing the data value', function (array $changes): void {
    $attributes = ['type' => 'image', 'url' => 'token', 'size_bytes' => 0, 'name' => null, 'meta' => []];
    expect(fn () => AttachmentData::from(array_replace($attributes, $changes)))->toThrow(TypeError::class);
})->with([
    'compound type' => [['type' => []]],
    'compound url' => [['url' => []]],
    'noninteger size' => [['size_bytes' => '4']],
    'compound name' => [['name' => []]],
    'nonarray metadata' => [['meta' => false]],
    'numeric metadata keys' => [['meta' => ['width']]],
]);
