<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Notifications\Contracts\IdempotentPushDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Internal\WakePushRelay;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use RuntimeException;
use stdClass;
use Throwable;

final class PushFixture
{
    public static array $sent = [];

    public static array $bulk = [];

    public static array $keys = [];

    public static bool $idempotent = false;

    public static bool $fail = false;

    public static bool $invalid = false;

    public static function boot(array $config = []): void
    {
        $providers = ChatomConfig::actorProviders();
        self::$sent = self::$bulk = self::$keys = [];
        self::$idempotent = self::$fail = false;
        self::$invalid = false;
        ChatomConfig::resetFixtures(app());
        Plugins::add(app(), PushFixturePlugin::class);
        ChatomConfig::override(['chatom.drivers.push' => 'probe', 'chatom.audit.enabled' => false,
            'chatom.actors.providers' => array_values(array_unique([PushUseActorProvider::class, ...$providers])), ...$config]);
        Bus::fake([WakePushRelay::class]);
    }

    public static function space(): SpaceId
    {
        return SpaceId::from('default');
    }

    public static function db()
    {
        return app(SpaceTransactions::class)->connection(self::space());
    }

    public static function rows(string $key = 'core.push.fanout'): Builder
    {
        return app(DeliveryLeases::class)->rows(self::space())->where('consumer_key', $key);
    }

    public static function channel(int $recipients = 1): Channel
    {
        return app(SpaceTransactions::class)->run(self::space(), function () use ($recipients): Channel {
            $repo = app(ChannelRepository::class);
            $channel = $repo->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1']);
            $repo->seatNewRoster($channel, ActorRef::of('user', '1'), []);
            $members = [];
            $strategy = app(SpaceDefinitions::class)->default()->idStrategyKey();
            for ($i = 0; $i < $recipients; $i++) {
                $members[] = [...match ($strategy) {
                    'bigint' => [], 'ulid' => ['id' => (string) Str::ulid()], default => ['id' => (string) Str::uuid7()],
                },
                    'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => 'recipient-'.$i,
                    'channel_role' => 'member', 'revision' => 1, 'joined_at' => now(), 'notifications' => true, 'notification_join_position' => 0];

                if (count($members) === 100) {
                    self::db()->table('chatom_members')->insert($members);
                    $members = [];
                }
            }

            if ($members !== []) {
                self::db()->table('chatom_members')->insert($members);
            }

            return $channel;
        });
    }

    public static function send(?Channel $channel = null, bool $silent = false, ?string $client = null): SendMessageResult
    {
        $channel ??= self::channel();

        return app(Messages::class)->send(new SendMessage(ChannelId::from((string) $channel->getKey()), ActorRef::of('user', '1'), MessageDocument::fromPlainText('private preview'), clientMessageId: $client, silent: $silent));
    }

    public static function drain(int $limit = 20000): void
    {
        app(DeliveryRelay::class)->processSpace(self::space(), $limit);
    }

    public static function expire(): void
    {
        self::rows()->where('status', 'leased')->update(['leased_until' => '2000-01-01 00:00:00']);
        self::rows('core.push')->where('status', 'leased')->update(['leased_until' => '2000-01-01 00:00:00']);
        app(DeliveryLeases::class)->recover(self::space());
    }

    public static function retry(): void
    {
        foreach (['core.push', 'core.push.fanout'] as $key) {
            self::rows($key)->where('status', 'pending')->update(['available_at' => DeliveryClock::now(self::db())]);
        }
    }

    /** Separate real server connection, forked before either competing transaction opens. */
    public static function race(Closure $first, Closure $second): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($sockets === false) {
            throw new RuntimeException('race socket unavailable');
        }
        DB::purge('testing');
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('race fork unavailable');
        }

        if ($pid === 0) {
            fclose($sockets[0]);
            fgets($sockets[1]);
            fwrite($sockets[1], "attempting\n");

            try {
                $second();
                fwrite($sockets[1], "committed\n");
            } catch (Throwable $e) {
                fwrite($sockets[1], 'failed:'.get_class($e).':'.$e->getMessage()."\n");
            }
            fclose($sockets[1]);
            // Avoid PHPUnit/Laravel teardown touching the parent's now-live database.
            posix_kill(getmypid(), SIGKILL);
            exit(1);
        }
        fclose($sockets[1]);
        stream_set_timeout($sockets[0], 10);

        try {
            self::db()->beginTransaction();
            $first();
            fwrite($sockets[0], "go\n");
            expect(trim((string) fgets($sockets[0])))->toBe('attempting');
            $read = [$sockets[0]];
            $write = $except = [];
            expect(stream_select($read, $write, $except, 0, 100000))->toBe(0);
            self::db()->commit();
            expect(trim((string) fgets($sockets[0])))->toBe('committed');
        } finally {
            if (self::db()->transactionLevel() > 0) {
                self::db()->rollBack();
            }
            fclose($sockets[0]);
            pcntl_waitpid($pid, $status);
        }
    }
}

final class PushFixturePlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.push');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'push.probe', 'implementation' => PushFixtureFactory::class, 'key' => 'push.probe'],
        ];
    }
}

final class PushFixtureFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        if (PushFixture::$invalid) {
            return new stdClass;
        }

        return PushFixture::$idempotent ? new ProbeIdempotentPushDriver : new ProbePushDriver;
    }
}

class ProbePushDriver implements PushDriver
{
    public function send(ActorRef $recipient, PushNotificationData $notification): void
    {
        expect(PushFixture::db()->transactionLevel())->toBe(0);
        PushFixture::$sent[] = [$recipient, $notification];

        if (PushFixture::$fail) {
            throw new RuntimeException('accepted then lost acknowledgement');
        }
    }

    public function sendBulk(array $recipients, PushNotificationData $notification): void
    {
        PushFixture::$bulk[] = [$recipients, $notification];
    }
}

final class ProbeIdempotentPushDriver extends ProbePushDriver implements IdempotentPushDriver
{
    public function sendIdempotent(ActorRef $recipient, PushNotificationData $notification, string $idempotencyKey): void
    {
        if (! in_array($idempotencyKey, PushFixture::$keys, true)) {
            PushFixture::$keys[] = $idempotencyKey;
            PushFixture::$sent[] = [$recipient, $notification];
        }

        if (PushFixture::$fail) {
            throw new RuntimeException('accepted then lost acknowledgement');
        }
    }
}

final readonly class PushUseActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Recipient';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class PushUseActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'use';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof PushUseActor;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): Actor => new PushUseActor($id), $ids));
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
