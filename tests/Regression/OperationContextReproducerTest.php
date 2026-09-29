<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\SendMessagePipeline;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    RegCh001NestedSendPipe::$armed = true;
    RegCh001NestedSendPipe::$inner = null;
    RegCh004RecordingPipe::$ran = false;
});

function opctxActor(string $id = 'a11c0110-c001-4000-8000-000000000001'): Actor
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
            return 'OpCtx';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function opctxRegister(Space $space): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);
}

function opctxChannel(Actor $sender): Channel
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

/**
 * Nested send must not overwrite the outer SendContext instance. Correct: both
 * messages exist and the outer send returns the outer body.
 */
it('REG-CH-001: nested send keeps an independent operation context', function (): void {
    $space = (new Space)
        ->id('nested-ctx')
        ->channelType('messaging')
        ->pipeline([
            ValidateContent::class,
            AuthorizeSender::class,
            RegCh001NestedSendPipe::class,
            PersistMessage::class,
        ]);
    opctxRegister($space);

    $sender = opctxActor();
    $channel = opctxChannel($sender);

    $outer = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'outer-nested-send',
        space: 'nested-ctx',
    ));

    expect($outer->body)->toBe('outer-nested-send')
        ->and(RegCh001NestedSendPipe::$inner)->toBeInstanceOf(Message::class)
        ->and(RegCh001NestedSendPipe::$inner?->body)->toBe('inner-nested-send')
        ->and((string) $outer->getKey())->not->toBe((string) RegCh001NestedSendPipe::$inner?->getKey())
        ->and(Message::query()->count())->toBe(2);
});

/**
 * A space may not drop mandatory persist. Correct: composition is rejected
 * before any pipe runs and nothing is written.
 */
it('REG-CH-004: pipeline override without PersistMessage is rejected before the command', function (): void {
    $space = (new Space)
        ->id('no-persist')
        ->channelType('messaging')
        ->pipeline([RegCh004RecordingPipe::class]);
    opctxRegister($space);

    $sender = opctxActor('a11c0110-c004-4000-8000-000000000004');
    $channel = opctxChannel($sender);

    $error = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'must-not-run',
            space: 'no-persist',
        ));
    } catch (Throwable $exception) {
        $error = $exception;
    }

    expect(RegCh004RecordingPipe::$ran)->toBeFalse()
        ->and($error)->toBeInstanceOf(InvalidPipelineException::class)
        ->and(Message::query()->count())->toBe(0);
});

/**
 * Atomic writes belong on the space's named connection, not an implicit default.
 */
it('REG-CH-005: send transaction uses a named space connection', function (): void {
    $source = (string) file_get_contents(
        (string) (new ReflectionClass(SendMessagePipeline::class))->getFileName(),
    );

    expect($source)->toContain('DB::connection(');
});

/**
 * Two space ids that share physical tables without an explicit alias must fail
 * closed instead of being treated as isolated (D06, compile-time).
 */
it('REG-CH-006: shared-table spaces fail closed instead of implying isolation', function (): void {
    $config = config('chatom');
    $config['spaces'] = [RegCh006SharedSpaceProvider::class];
    $config['default_space'] = DefaultSpaceProvider::class;

    ChatomConfig::set('chatom', $config);

    expect(fn () => app(RuntimeDefinitions::class))
        ->toThrow(SharedStorageException::class);
});

final class RegCh001NestedSendPipe implements MessagePipe
{
    public static bool $armed = true;

    public static ?Message $inner = null;

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if (self::$armed) {
            self::$armed = false;
            self::$inner = app(MessageService::class)->send(new SendMessageInput(
                channelId: $data->channelId,
                sender: $data->sender,
                body: 'inner-nested-send',
                space: $data->space,
            ));
        }

        return $next($data);
    }
}

final class RegCh004RecordingPipe implements MessagePipe
{
    public static bool $ran = false;

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        self::$ran = true;

        return $next($data);
    }
}

final class RegCh006SharedSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('shared-crm')->channelType('messaging');
    }
}
