<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\PipelineTesting;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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
    RegOperationSpaceProvider::$definition = $space;
    $provider = RegOperationSpaceProvider::class;
    $namespace = FixturePlugins::namespaceOf($provider);
    FixturePlugins::add(app(), $namespace, [['space', [new SpaceDefinition($space->getId(), $provider)]]]);
    ChatomConfig::override([]);
}

final class RegOperationSpaceProvider extends ChatSpaceProvider
{
    public static Space $definition;

    public function space(Space $space): Space
    {
        return self::$definition;
    }
}

function opctxChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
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

/**
 * Nested send must not overwrite the outer OperationContext instance. Correct: both
 * messages exist and the outer send returns the outer body.
 */
it('REG-CH-001: nested send keeps an independent operation context', function (): void {
    $space = (new Space)
        ->id('nested-ctx')->aliasOf('default')
        ->channelType('messaging')
        ->stage(StageDefinition::make('test.nested')->for('message.send')->in(Phase::Project)->effects(Effects::Db)->handledBy(RegCh001NestedSendPipe::class));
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
 * before any stage runs and nothing is written. The core persist stage id is
 * reserved, so a contribution that reuses it is refused by the plugin graph
 * compiler (PLUGIN_DUPLICATE_CONTRIBUTION) — the earliest typed gate, before a
 * pipeline is ever compiled for the operation.
 */
it('REG-CH-004: replacing the mandatory persist stage is rejected before the command', function (): void {
    $sender = opctxActor('a11c0110-c004-4000-8000-000000000004');
    $channel = opctxChannel($sender);
    PipelineTesting::stage(app(), StageDefinition::make('core.persist-message')->for('message.send')
        ->in(Phase::Persist)->effects(Effects::Db)->handledBy(RegCh004RecordingPipe::class));
    ChatomConfig::override([]);

    $error = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'must-not-run',
        ));
    } catch (Throwable $exception) {
        $error = $exception;
    }

    expect(RegCh004RecordingPipe::$ran)->toBeFalse()
        ->and($error)->toBeInstanceOf(InvalidPluginGraphException::class)
        ->and($error?->getMessage())->toContain('PLUGIN_DUPLICATE_CONTRIBUTION stage core.persist-message')
        ->and(DB::connection('testing')->table('chatom_messages')->count())->toBe(0);
});

/**
 * Atomic writes belong on the space's named connection, not an implicit default.
 */
it('REG-CH-005: send transaction uses a named space connection', function (): void {
    IsolatedSpaceDatabase::register('reg_named');

    try {
        $space = (new Space)->id('reg_named')->connection('reg_named')->tablePrefix('chatom')->channelType('messaging')->feature('attachments', false)
            ->models(['channel' => RegNamedChannel::class, 'member' => RegNamedMember::class, 'message' => RegNamedMessage::class]);
        opctxRegister($space);
        $space = app(SpaceRegistry::class)->get('reg_named');
        (new SchemaFixtures)->migrate($space);
        $sender = opctxActor();
        $channel = app(ChannelRepository::class)->create([
            'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
        ], space: 'reg_named');
        $channels = app(ChannelRepository::class);
        $channels->transitionMembershipAdd(
            context: $channels->lockMembershipTransition(channelId: (string) $channel->getKey(), userId: ActorRef::of('user', $sender->getChatomId()), space: 'reg_named'),
            role: MemberRole::Member,
        );
        $message = app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(), sender: $sender, body: 'named connection', space: 'reg_named',
        ));
        expect(DB::connection('reg_named')->table('chatom_messages')->count())->toBe(1)
            ->and(Message::query()->count())->toBe(0)
            ->and($message->getConnectionName())->toBe('reg_named');
    } finally {
        IsolatedSpaceDatabase::tearDown();
    }
});

/**
 * Two space ids that share physical tables without an explicit alias must fail
 * closed instead of being treated as isolated (compile-time).
 */
it('REG-CH-006: shared-table spaces fail closed instead of implying isolation', function (): void {
    $config = config('chatom');
    $config['spaces'] = [RegCh006SharedSpaceProvider::class];
    $config['default_space'] = DefaultSpaceProvider::class;

    ChatomConfig::set('chatom', $config);

    expect(fn () => app(RuntimeDefinitions::class))
        ->toThrow(InvalidSchemaException::class, 'chatom_channels');
});

final class RegCh001NestedSendPipe implements Stage
{
    public static bool $armed = true;

    public static ?Message $inner = null;

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if (self::$armed) {
            self::$armed = false;
            self::$inner = app(MessageService::class)->send(new SendMessageInput(
                channelId: $data->channelId,
                sender: $data->sender,
                body: 'inner-nested-send',
                space: $data->space,
            ));
        }

    }
}

final class RegCh004RecordingPipe implements Stage
{
    public static bool $ran = false;

    public function handle(OperationContext $context): void
    {
        self::$ran = true;

    }
}

final class RegCh006SharedSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('shared-crm')->tablePrefix('chatom')->channelType('messaging');
    }
}

class RegNamedChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'reg_named';

    protected string $chatomEntity = 'channels';
}

class RegNamedMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'reg_named';

    protected string $chatomEntity = 'members';
}

class RegNamedMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'reg_named';

    protected string $chatomEntity = 'messages';
}
