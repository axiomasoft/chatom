<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    PipelineMarkerRecorder::reset();
});

function overrideSender(string|int $id = '73c79ae4-6cbd-9efc-b124-f3b63f4ecad9'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Override User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * Register a fresh SpaceRegistry carrying the default space plus the given custom
 * space, so the pipeline resolves the custom space from the container singleton.
 */
function registerOverrideSpace(Space $space): void
{
    ContributedStageSpaceProvider::$definition = $space;
    $provider = ContributedStageSpaceProvider::class;
    $namespace = FixturePlugins::namespaceOf($provider);
    FixturePlugins::add(app(), $namespace, [['spaceDefinition', [new SpaceDefinition($space->getId(), $provider)]]]);
    ChatomConfig::override([]);
}

/**
 * A channel + active membership for the sender, on the default-space schema that
 * RefreshDatabase already built. The custom spaces in this file carry no table
 * prefix/model map, so they resolve to the same default chatom_* tables.
 */
function overrideChannelWithMember(Actor $sender, string $type = 'messaging'): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('places channel-scoped and space-owned stages around the fixed core chain', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.type-marker')->for('message.send')->in(Phase::Validate)
        ->onlyFor(channelType: 'messaging')->after('core.content-filters')->handledBy(TypeMarkerStage::class));
    $space = (new Space)->id('contributed')->aliasOf('default')->channelType('messaging')
        ->stage(StageDefinition::make('test.first')->for('message.send')->in(Phase::Validate)
            ->before('core.content-filters')->handledBy(OverrideMarkerA::class))
        ->stage(StageDefinition::make('test.space-marker')->for('message.send')->in(Phase::Project)->handledBy(SpaceMarkerStage::class));
    registerOverrideSpace($space);
    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender);
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: $sender, body: 'contributed stages', space: 'contributed',
    ));

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1)
        ->and(PipelineMarkerRecorder::$ran)->toBe(['override-a', 'type-marker', 'space-marker']);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: $sender, body: 'default space',
    ));
    expect(PipelineMarkerRecorder::$ran)->toBe(['override-a', 'type-marker', 'space-marker', 'type-marker']);
});

it('retains mandatory content limits for a space with no contributed stages', function (): void {
    ChatomConfig::set('chatom.messages.max_length', 5);

    $space = (new Space)
        ->id('plain')->aliasOf('default')
        ->channelType('messaging');

    registerOverrideSpace($space);

    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender);

    // The global ValidateLength IS in play, so an over-long body is rejected —
    // proof the global pipeline (not an override) ran.

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'definitely longer than five',
            space: 'plain',
        ));
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason()->code())->toBe('message_too_long')
        ->and(Message::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Marker pipes + recorder — observable proof of which pipes executed and when
// ---------------------------------------------------------------------------

/**
 * A process-wide ordered log of which marker pipes executed during a send. Reset
 * per test so assertions read only the current send's trail.
 */

/**
 * Base marker: records its label, then continues the pipeline unchanged.
 */
