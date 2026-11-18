<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Outbox;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Support\Security\MatrixAgentProvider;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class AgentFixture
{
    public static int $version = 1;

    public static array $supported = [1];

    public static string $key = 'matrix';

    public static string $handler = FaultAgentHandler::class;

    public static bool $durable = true;

    public static bool $selected = true;

    public static bool $otherVersion = false;

    public static ?Closure $work = null;

    public static array $invocations = [];

    public static function boot(): void
    {
        self::$version = 1;
        self::$supported = [1];
        self::$key = 'matrix';
        self::$handler = FaultAgentHandler::class;
        self::$durable = true;
        self::$selected = true;
        self::$otherVersion = false;
        self::$work = null;
        self::$invocations = [];
        $providers = ChatomConfig::actorProviders();
        ChatomConfig::resetFixtures(app());
        Plugins::add(app(), AgentFixturePlugin::class);
        ChatomConfig::override([
            'chatom.actors.providers' => [MatrixAgentProvider::class, OtherAgentProvider::class, ...$providers],
            'chatom.audit.enabled' => false,
        ]);
    }

    public static function space(): SpaceId
    {
        return SpaceId::from('default');
    }

    public static function channel(): Channel
    {
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1']);
        foreach ([ActorRef::of('user', '1'), ActorRef::of('matrixbot', 'bot')] as $actor) {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => $actor->type,
                'actor_id' => $actor->id, 'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
        }

        return $channel;
    }

    public static function send(?Channel $channel = null, string $body = 'accepted input'): SendMessageResult
    {
        $channel ??= self::channel();

        return app(Messages::class)->send(SendMessage::text(ChannelId::from((string) $channel->getKey()), ActorRef::of('user', '1'), $body));
    }

    public static function rows(): Builder
    {
        return app(DeliveryLeases::class)->rows(self::space())->where('consumer_key', 'core.agent');
    }

    public static function journal(string $logical = 'agent_reply_slots'): Builder
    {
        return app(SpaceTransactions::class)->connection(self::space())->table('chatom_'.$logical);
    }

    public static function retry(): void
    {
        self::rows()->update(['available_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection(self::space()))]);
        app(DeliveryRelay::class)->processSpace(self::space(), 1);
    }
}

final class FaultAgentHandler implements DurableAgentHandler
{
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        expect(app(SpaceTransactions::class)->connection($invocation->space)->transactionLevel())->toBe(0);
        AgentFixture::$invocations[] = $invocation;

        if (AgentFixture::$work !== null) {
            (AgentFixture::$work)($invocation, $reply);
        }
    }
}

final class ReplacementAgentHandler implements DurableAgentHandler
{
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        new FaultAgentHandler()->handle($invocation, $reply);
    }
}

final class LegacyAgentHandler implements AgentHandler
{
    public function key(): string
    {
        return 'matrix';
    }

    public function handle(AgentTrigger $trigger, AgentReply $reply): void
    {
        $reply->send('legacy');
    }
}

final class SelectedAgentTrigger implements TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return AgentFixture::$selected;
    }
}

final class AgentFixturePlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.durable-agent');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->agent(new AgentDefinition('matrixbot', AgentFixture::$handler, SelectedAgentTrigger::class,
            durable: AgentFixture::$durable, handlerKey: AgentFixture::$key, version: AgentFixture::$version,
            supportedVersions: AgentFixture::$supported));

        if (AgentFixture::$otherVersion) {
            $registrar->agent(new AgentDefinition('other_bot', FaultAgentHandler::class, SelectedAgentTrigger::class,
                durable: true, handlerKey: 'other', version: 2, supportedVersions: [2]));
        }
    }
}

final class OtherAgentProvider implements ActorProvider
{
    public function type(): string
    {
        return 'other_bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function recognizes(Actor $actor): bool
    {
        return false;
    }

    public function resolveMany(array $ids): array
    {
        return [];
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
