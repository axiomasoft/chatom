<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves SendMessagePipeline composes the per-send pipeline as
 *   [ ...(space.pipelineOverride ?? global), ...type.extraPipes, ...space.extraPipes ]
 *
 * Observability over privacy (the pipes() method is private): each marker pipe
 * appends its label to a shared static recorder when it runs, so the test asserts
 * WHICH pipes executed and in WHAT order via that observable side-effect. The
 * space's override list ends with the real PersistMessage so the send still
 * stores a Message and MessageService::send returns it.
 */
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
    $registry = new SpaceRegistry;
    $registry->register((new DefaultSpaceProvider)->resolve());
    $registry->register($space);

    app()->instance(SpaceRegistry::class, $registry);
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

it('replaces the global base pipeline with the space override, then appends type then space extra pipes', function (): void {
    // A channel type whose extraPipes carry one marker that must append AFTER the
    // override list and BEFORE the space's own extra pipes.
    $registry = ChannelTypeRegistry::fromConfig(config('chatom.channel_types', []));
    $registry->register(type: 'marked', definition: ChannelTypeDefinition::fromArray([
        'slow_mode_seconds' => 0,
        'grants' => ['member' => ['send_message']],
        'extra_pipes' => [TypeMarkerPipe::class],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);

    // The space REPLACES the global send pipeline with [OverrideA, PersistMessage]
    // (PersistMessage keeps the send functional) and appends one space extra pipe.
    $space = (new Space)
        ->id('overridden')
        ->channelType('marked')
        ->pipeline([
            ValidateContent::class,
            AuthorizeSender::class,
            OverrideMarkerA::class,
            PersistMessage::class,
        ])
        ->pipes([SpaceMarkerPipe::class]);

    registerOverrideSpace($space);

    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender, type: 'marked');

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'routed through the override pipeline',
        space: 'overridden',
    ));

    // The send still persists (PersistMessage was part of the override list).
    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);

    // Observable order: override pipe -> type extra pipe -> space extra pipe.
    // (PersistMessage runs between OverrideMarkerA and TypeMarkerPipe but does not
    // record into the marker list, so it does not appear here.)
    expect(PipelineMarkerRecorder::$ran)->toBe([
        'override-a',
        'type-marker',
        'space-marker',
    ]);
});

it('runs the global send pipeline unchanged when the space sets no pipeline override (parity)', function (): void {
    ChatomConfig::set('chatom.messages.max_length', 5);

    // A space with NO ->pipeline() override: pipelineOverride() is null, so the
    // pipeline must fall back to the global chatom.pipeline.send_message list.
    $space = (new Space)
        ->id('plain')
        ->channelType('messaging');

    registerOverrideSpace($space);

    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender);

    // The global NormalizeContent IS in play, so an over-long body is rejected —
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
        ->and($reject->reason())->toBe('message_too_long')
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
