<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function opctx2Actor(string $id = 'b22c0220-c002-4000-8000-000000000002'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'OpCtx2';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function opctx2Register(Space $space): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);
}

function opctx2Channel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('does not install SendContext on the container during a send', function (): void {
    $sender = opctx2Actor();
    $channel = opctx2Channel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no-container-context',
    ));

    expect(app()->bound(SendContext::class))->toBeFalse();
});

it('rejects omitting each mandatory stage before the transaction', function (string $missing): void {
    $stages = array_values(array_filter(
        [ValidateContent::class, AuthorizeSender::class, PersistMessage::class],
        fn (string $stage): bool => $stage !== $missing,
    ));

    $space = (new Space)
        ->id('omit-stage')
        ->channelType('messaging')
        ->pipeline($stages);
    opctx2Register($space);

    $sender = opctx2Actor('b22c0220-c002-4000-8000-000000000003');
    $channel = opctx2Channel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'must-not-write',
        space: 'omit-stage',
    )))->toThrow(InvalidPipelineException::class);

    expect(Message::query()->count())->toBe(0);
})->with([
    'ValidateContent' => ValidateContent::class,
    'AuthorizeSender' => AuthorizeSender::class,
    'PersistMessage' => PersistMessage::class,
]);

it('rejects reordering mandatory stages before the transaction', function (): void {
    $space = (new Space)
        ->id('reordered')
        ->channelType('messaging')
        ->pipeline([
            PersistMessage::class,
            ValidateContent::class,
            AuthorizeSender::class,
        ]);
    opctx2Register($space);

    $sender = opctx2Actor('b22c0220-c002-4000-8000-000000000004');
    $channel = opctx2Channel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'reordered-must-not-write',
        space: 'reordered',
    )))->toThrow(InvalidPipelineException::class);

    expect(Message::query()->count())->toBe(0);
});
