<?php

declare(strict_types=1);
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Operations\Contracts\Stage;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Schema\Migrations\StepMigration;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Assert;
use PHPUnit\TextUI\CliArguments\Builder;
use PHPUnit\TextUI\Configuration\Registry;
use PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration;

// Private child of forum-paired.php. The framework lock and this probe are shared;
// every product class must load from the requested immutable Git archive.
$input = json_decode(base64_decode($argv[1]), true, flags: JSON_THROW_ON_ERROR);
require dirname(__DIR__, 2).'/vendor/autoload.php';
Registry::init(
    (new Builder)->fromParameters([]),
    DefaultConfiguration::create(),
);
$mapping = [];
foreach (['core', 'forum', 'testkit'] as $slug) {
    $path = $input['snapshot'].'/packages/'.$slug;
    $manifest = json_decode(file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($manifest['autoload']['psr-4'] as $prefix => $relative) {
        $mapping[$prefix] = $path.'/'.$relative;
    }
}
uksort($mapping, static fn ($a, $b): int => strlen($b) <=> strlen($a));
spl_autoload_register(static function (string $class) use ($mapping): void {
    if (! str_starts_with($class, 'Chatom\\')) {
        return;
    }
    foreach ($mapping as $prefix => $path) {
        if (str_starts_with($class, $prefix)) {
            $file = $path.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

            if (is_file($file)) {
                require $file;

                return;
            }
        }
    }

    throw new RuntimeException('Forum probe escaped snapshot: '.$class);
}, true, true);

final readonly class ForumBudgetActor implements Actor
{
    public function getChatomId(): string
    {
        return '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    }

    public function getChatomName(): string
    {
        return 'Local budget actor';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class ForumBudgetActors implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof ForumBudgetActor;
    }

    public function resolveMany(array $ids): array
    {
        return array_fill_keys($ids, new ForumBudgetActor);
    }

    public function fromRequest(Request $request): ?Actor
    {
        return new ForumBudgetActor;
    }
}

final class ForumBudgetBroadcast implements BroadcastDriver
{
    public array $events = [];

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->events[] = $payload['id'];
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        $this->events[] = $payload['id'];
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
}

$probe = new class('forum-budget') extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, ForumServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('chatom.actors.providers', [ForumBudgetActors::class]);
        $app['config']->set('chatom-forum.connection', 'testing');
        $app['config']->set('chatom.drivers.broadcast', 'null');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
    }

    // Always in-memory, regardless of inherited server DB environment.
    protected function databaseConnection(): array
    {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    }

    public function sample(): array
    {
        $this->setUp();
        $assertionsBefore = Assert::getCount();

        try {
            $connection = $this->app->make('db')->connection('testing');
            $this->assertSame('sqlite', $connection->getDriverName());
            $this->assertSame(':memory:', $connection->getDatabaseName());
            $driver = new ForumBudgetBroadcast;
            DriverTesting::register($this->app, 'broadcast', 'forum-budget', static fn () => $driver);
            ChatomConfig::set('chatom.drivers.broadcast', 'forum-budget');
            $this->app->bind(PublishMessageCreated::class,
                static function (): Stage {
                    throw new RuntimeException('Controlled lost accelerator');
                });
            $this->app->bind(PublishMutation::class,
                static function (): Stage {
                    throw new RuntimeException('Controlled lost accelerator');
                });
            $space = SpaceId::from('forum');
            $actor = new ForumBudgetActor;
            $viewer = ActorRef::of('user', $actor->getChatomId());
            $topics = [];
            $created = hrtime(true);
            for ($i = 0; $i < 4; $i++) {
                $topics[] = $this->app->make(ForumOperations::class)->runFor(
                    ForumTopic::class, ForumPlugin::CREATE_TOPIC,
                    $actor, new CreateTopicCommand('Bounded topic '.$i, $actor, 'needle body '.$i));
            }
            $connection = $topics[0]->getConnection();
            $readings = [];
            foreach ([1, 4] as $limit) {
                // One untimed warm-up per input, then three bounded reads, not a load benchmark.
                $read = fn () => $this->app->make(ForumFeedReader::class)->paginate(
                    new ForumFeedQuery($space, $viewer, limit: $limit));
                $read();
                for ($i = 0; $i < 3; $i++) {
                    $connection->enableQueryLog();
                    $connection->flushQueryLog();
                    $started = hrtime(true);
                    $page = $read();
                    $elapsed = (hrtime(true) - $started) / 1e6;
                    $queries = $connection->getQueryLog();
                    $connection->disableQueryLog();
                    $this->assertCount($limit, $page->items);
                    $readings[$limit][] = ['latency_ms' => $elapsed, 'queries' => count($queries),
                        'sql_sha256' => hash('sha256', json_encode(array_column($queries, 'query'), JSON_THROW_ON_ERROR))];
                }
            }
            $dirty = fn () => ForumTopic::query()->where('needs_rerank', true)->count();
            $dirtyBefore = $dirty();
            $this->assertSame(4, $dirtyBefore);
            $started = hrtime(true);
            $this->assertSame(0, Artisan::call('chatom:forum:rerank', ['--chunk' => 2]));
            $rerankMs = (hrtime(true) - $started) / 1e6;
            $this->assertSame(0, $dirty());
            $rows = $this->app->make(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.broadcast');
            $pending = (clone $rows)->where('status', 'pending')->count();
            $this->assertSame(12, $pending);
            $this->assertSame([], $driver->events);
            $ids = (clone $rows)->pluck('source_event_id')->all();
            $started = hrtime(true);
            $processed = $this->app->make(DeliveryRelay::class)->processSpace($space, 12);
            $drainMs = (hrtime(true) - $started) / 1e6;
            $lagMs = (hrtime(true) - $created) / 1e6;
            $this->assertSame(12, $processed);
            $this->assertSame(12, (clone $rows)->where('status', 'succeeded')->count());
            $this->assertSame(0, (clone $rows)->where('status', 'pending')->count());
            $this->assertCount(12, array_unique($driver->events));
            $this->assertEqualsCanonicalizing($ids, $driver->events);
            $this->app->make(DeliveryRelay::class)->processSpace($space, 12);
            $this->assertCount(12, $driver->events);

            return ['reads' => $readings, 'rerank' => ['ms' => $rerankMs, 'before' => $dirtyBefore, 'after' => $dirty()],
                'delivery' => ['drain_ms' => $drainMs, 'creation_to_drain_ms' => $lagMs, 'before' => $pending, 'after' => 0,
                    'processed' => $processed, 'event_ids' => $ids, 'delivered_ids' => $driver->events], 'assertions' => Assert::getCount() - $assertionsBefore];
        } finally {
            $this->tearDown();
        }
    }
};

$sample = $probe->sample();
$classes = [];
$generated = [];
foreach (get_declared_classes() as $class) {
    $reflection = new ReflectionClass($class);
    $file = $reflection->getFileName();

    if ($reflection->isAnonymous() && str_starts_with((string) $file, sys_get_temp_dir().'/chatom-package-schema-'.getmypid().'/')
        && is_subclass_of($class, StepMigration::class)) {
        $generated[basename($file)] = hash_file('sha256', $file);

        continue;
    }

    if (preg_match('/^Chatom\\\\Testkit\\\\ChatomFixture([a-f0-9]{64})$/', $class, $match) === 1
        && $file === sys_get_temp_dir().'/chatom-fixture-plugins-'.getmypid().'/'.$match[1].'.php'
        && is_subclass_of($class, Plugin::class)) {
        $generated['plugin-'.basename($file)] = hash_file('sha256', $file);

        continue;
    }

    if (str_starts_with($class, 'Chatom\\') && $class !== $probe::class && ! str_starts_with((string) $file, $input['snapshot'].'/packages/')) {
        throw new RuntimeException('Loaded product outside requested source: '.$class);
    }

    if ($file !== false && (str_contains($file, '/vendor/') || str_starts_with($file, $input['snapshot'].'/packages/'))) {
        $classes[$class] = str_replace([$input['snapshot'], dirname(__DIR__, 2)], ['@snapshot', '@workspace'], $file);
    }
}
ksort($classes);
echo json_encode(['source_sha' => $input['source_sha'], 'sample' => $sample, 'loaded_classes' => $classes, 'generated_migrations' => $generated], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
