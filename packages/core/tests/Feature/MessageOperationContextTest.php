<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;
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
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_type' => 'user', 'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('does not install OperationContext on the container during a send', function (): void {
    $sender = opctx2Actor();
    $channel = opctx2Channel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no-container-context',
    ));

    expect(app()->bound(OperationContext::class))->toBeFalse();
});

it('keeps each context and persisted fact separate when a stage sends a nested message', function (): void {
    NestedSendStage::$observed = [];
    NestedSendStage::$inside = false;
    LegacyRegistration::stage(app(), StageDefinition::make('test.nested-send')->for('message.send')
        ->in(Phase::Project)->effects(Effects::Db)->handledBy(NestedSendStage::class));
    ChatomConfig::override([]);
    $sender = opctx2Actor();
    $channel = opctx2Channel($sender);
    $outer = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: $sender, body: 'outer',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(NestedSendStage::$observed)->toHaveCount(2)
        ->and(NestedSendStage::$observed[0]['operation'])->not->toBe(NestedSendStage::$observed[1]['operation'])
        ->and(NestedSendStage::$observed[0]['message'])->toBe((string) $outer->getKey())
        ->and(app()->bound(OperationContext::class))->toBeFalse();
});
