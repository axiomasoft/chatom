<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PDO;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "receipt actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('receipt-actor') extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);
    }

    public function boot(): Application
    {
        return $this->createApplication();
    }
};

$app = $case->boot();
$app->instance('receipt-actor-payload', $payload);

try {
    $result = runReceiptActor($payload);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'failed',
        'sqlstate' => $exception instanceof ReceiptContentionException ? $exception->sqlstate : null,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function runReceiptActor(array $payload): array
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    config()->set('database.connections.testing', [
        'driver' => 'pgsql',
        'host' => $connection['host'],
        'port' => $connection['port'],
        'database' => $connection['database'],
        'username' => $connection['username'],
        'password' => $connection['password'],
        'charset' => 'utf8',
        'prefix' => '',
        'search_path' => 'public',
        'sslmode' => 'prefer',
    ]);
    DB::purge('testing');
    DB::reconnect('testing');
    DB::statement("set lock_timeout = '15s'");
    DB::statement("set statement_timeout = '20s'");

    $prefix = (string) $payload['prefix'];
    $storage = app(StorageSettings::class);
    $space = (new Space)->id('race')->connection('testing')->tablePrefix($prefix)->materialize(
        tableNames: $storage->tables,
        models: $storage->models,
        defaultIdStrategy: app(IdStrategySettings::class)->default->value,
        defaultConnection: 'testing',
    );
    $registry = app(SpaceRegistry::class);
    app()->instance(SpaceRegistry::class, new SpaceRegistry([...$registry->all(), 'race' => $space]));
    $intent = new ReceiptIntent(
        actor: ActorRef::of('user', 'actor-race'),
        operation: 'message.send',
        targetKey: 'channel:race',
        clientKey: 'race-key',
        fingerprint: OperationFingerprint::version1(['body' => 'race', 'target' => 'channel:race']),
    );
    $pdo = sidePdo($connection);
    $backend = (int) DB::connection('testing')->selectOne('select pg_backend_pid() as pid')->pid;
    $role = (string) $payload['role'];
    $isolation = is_string($payload['isolation'] ?? null) ? $payload['isolation'] : null;

    if ($role === 'B') {
        waitForGate($pdo, $prefix);
    }

    $store = app(IdempotencyReceiptStore::class);

    try {
        $result = $store->execute(
            space: $space,
            intent: $intent,
            work: function () use ($role, $pdo, $prefix, $payload): ReceiptCompletion {
                if ($role === 'B') {
                    throw new RuntimeException('loser must not run the domain callback');
                }

                DB::connection('testing')->table($prefix.'_side')->insert(['id' => 'winner']);
                signalAndWait($pdo, $prefix, (int) $payload['lock_key']);

                return new ReceiptCompletion(
                    outcome: ReceiptCode::Created,
                    resourceType: 'message',
                    resourceId: 'winner',
                    deliveryIntentId: null,
                );
            },
            isolation: $isolation,
        );
    } catch (ReceiptContentionException $exception) {
        return [
            'status' => 'retry',
            'code' => null,
            'sqlstate' => $exception->sqlstate,
            'backend_pid' => $backend,
            'message' => $exception->getMessage(),
        ];
    }

    return [
        'status' => 'ok',
        'code' => $result->code->value,
        'sqlstate' => null,
        'backend_pid' => $backend,
        'message' => null,
    ];
}

/**
 * @param  array<string, mixed>  $connection
 */
function sidePdo(array $connection): PDO
{
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $connection['host'], (int) $connection['port'], $connection['database']),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->exec("set lock_timeout = '15s'");
    $pdo->exec("set statement_timeout = '20s'");

    return $pdo;
}

function signalAndWait(PDO $pdo, string $prefix, int $lockKey): void
{
    $pdo->exec('insert into '.$prefix.'_gate (id) values (1)');
    $statement = $pdo->prepare('select pg_advisory_lock(?)');
    $statement->execute([$lockKey]);
    $statement->fetch();
}

function waitForGate(PDO $pdo, string $prefix): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        $found = $pdo->query('select id from '.$prefix.'_gate')->fetchColumn();

        if ($found !== false) {
            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('receipt race gate was not signaled');
}
