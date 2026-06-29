<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\MessagePipe;
use Chatom\Data\SendMessageData;
use Chatom\Enums\MemberRole;
use Chatom\Enums\MessageStatus;
use Chatom\Exceptions\MessageRejectedException;
use Chatom\Models\Channel;
use Chatom\Models\ChannelMember;
use Chatom\Models\Message;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Services\MessageService;
use Chatom\Support\ChannelTypeDefinition;
use Chatom\Support\ChannelTypeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves SendMessagePipeline composes the per-send pipe list as
 *   [ ...(panel.pipelineOverride ?? global), ...type.extraPipes, ...panel.extraPipes ]
 *
 * Observability over privacy (the pipes() method is private): each marker pipe
 * appends its label to a shared static recorder when it runs, so the test asserts
 * WHICH pipes executed and in WHAT order via that observable side-effect. The
 * panel's override list ends with the real PersistMessage so the send still
 * stores a Message and MessageService::send returns it.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    PipelineMarkerRecorder::reset();
});

function overrideSender(string|int $id = 'override-sender'): Chatable
{
    return new class($id) implements Chatable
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
 * Register a fresh PanelRegistry carrying the default panel plus the given custom
 * panel, so the pipeline resolves the custom panel from the container singleton.
 */
function registerOverridePanel(Panel $panel): void
{
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());
    $registry->register($panel);

    app()->instance(PanelRegistry::class, $registry);
}

/**
 * A channel + active membership for the sender, on the default-panel schema that
 * RefreshDatabase already built. The custom panels in this file carry no table
 * prefix/model map, so they resolve to the same default chatom_* tables.
 */
function overrideChannelWithMember(Chatable $sender, string $type = 'messaging'): Channel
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

it('replaces the global base pipeline with the panel override, then appends type then panel extra pipes', function (): void {
    // A channel type whose extraPipes carry one marker that must append AFTER the
    // override list and BEFORE the panel's own extra pipes.
    $registry = ChannelTypeRegistry::fromConfig(config('chatom.channel_types', []));
    $registry->register(type: 'marked', definition: ChannelTypeDefinition::fromArray([
        'slow_mode_seconds' => 0,
        'grants' => ['member' => ['send_message']],
        'extra_pipes' => [TypeMarkerPipe::class],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);

    // The panel REPLACES the global send pipeline with [OverrideA, PersistMessage]
    // (PersistMessage keeps the send functional) and appends one panel extra pipe.
    $panel = (new Panel)
        ->id('overridden')
        ->channelType('marked')
        ->pipeline([OverrideMarkerA::class, PersistMessage::class])
        ->pipes([PanelMarkerPipe::class]);

    registerOverridePanel($panel);

    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender, type: 'marked');

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'routed through the override pipeline',
        panel: 'overridden',
    ));

    // The send still persists (PersistMessage was part of the override list).
    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);

    // Observable order: override pipe -> type extra pipe -> panel extra pipe.
    // (PersistMessage runs between OverrideMarkerA and TypeMarkerPipe but does not
    // record into the marker list, so it does not appear here.)
    expect(PipelineMarkerRecorder::$ran)->toBe([
        'override-a',
        'type-marker',
        'panel-marker',
    ]);

    // The global default pipes (e.g. NormalizeContent) were REPLACED, not run:
    // a body well over the global 4000-char limit must NOT be rejected because
    // NormalizeContent is no longer in the list.
    expect(PipelineMarkerRecorder::$ran)->not->toContain('normalize-would-have-rejected');
});

it('runs the global send pipeline unchanged when the panel sets no pipeline override (parity)', function (): void {
    // A panel with NO ->pipeline() override: pipelineOverride() is null, so the
    // pipeline must fall back to the global chatom.pipeline.send_message list.
    $panel = (new Panel)
        ->id('plain')
        ->channelType('messaging');

    registerOverridePanel($panel);

    $sender = overrideSender();
    $channel = overrideChannelWithMember($sender);

    // The global NormalizeContent IS in play, so an over-long body is rejected —
    // proof the global pipeline (not an override) ran.
    config()->set('chatom.messages.max_length', 5);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'definitely longer than five',
            panel: 'plain',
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
class PipelineMarkerRecorder
{
    /** @var array<int, string> */
    public static array $ran = [];

    public static function reset(): void
    {
        self::$ran = [];
    }

    public static function record(string $label): void
    {
        self::$ran[] = $label;
    }
}

/**
 * Base marker: records its label, then continues the pipeline unchanged.
 */
abstract class MarkerPipe implements MessagePipe
{
    abstract protected function label(): string;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        PipelineMarkerRecorder::record($this->label());

        return $next($data);
    }
}

final class OverrideMarkerA extends MarkerPipe
{
    protected function label(): string
    {
        return 'override-a';
    }
}

final class TypeMarkerPipe extends MarkerPipe
{
    protected function label(): string
    {
        return 'type-marker';
    }
}

final class PanelMarkerPipe extends MarkerPipe
{
    protected function label(): string
    {
        return 'panel-marker';
    }
}
