<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\ChatomServiceProvider;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "membership transition actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('membership-transition-actor') extends PackageTestCase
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
$app->instance('membership-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runMembershipTransitionActor($payload), JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    $code = $exception instanceof MembershipTransitionException
        ? $exception->errorCode()
        : 'failed';

    fwrite(STDOUT, json_encode([
        'status' => 'ok',
        'code' => $code,
        'message' => $exception->getMessage(),
        'backend_pid' => (int) DB::selectOne('select pg_backend_pid() as pid')->pid,
    ], JSON_THROW_ON_ERROR)."\n");
    exit(0);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function runMembershipTransitionActor(array $payload): array
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    config()->set('database.connections.testing', $connection);
    config()->set('database.default', 'testing');
    DB::purge('testing');
    DB::reconnect('testing');
    DB::statement("set lock_timeout = '15s'");
    DB::statement("set statement_timeout = '20s'");

    $backendPid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $role = (string) $payload['role'];
    $scenario = (string) $payload['scenario'];
    $channelId = (string) $payload['channel_id'];
    $ownerId = (string) $payload['owner_id'];
    $targetId = (string) $payload['target_id'];

    if ($role === 'B') {
        waitForMembershipGate($connection);
    }

    $service = app(ChannelService::class);
    $owner = actorStub($ownerId);
    $target = actorStub($targetId);
    $channel = $service->find($channelId) ?? throw new RuntimeException('channel missing for race');

    $perform = static fn (): string => match ($scenario) {
        'add_add' => runAdd($service, $channel, $target, $owner, hold: false),
        'add_remove' => $role === 'A'
            ? runRemove($service, $channel, $target, hold: false)
            : runAdd($service, $channel, $target, $owner, hold: false),
        'remove_rejoin' => $role === 'A'
            ? runRemove($service, $channel, $target, hold: false)
            : runAdd($service, $channel, $target, $owner, hold: false),
        'role_remove' => $role === 'A'
            ? runRemove($service, $channel, $target, hold: false)
            : runRole($service, $channel, $target, hold: false),
        'last_owner' => runLastOwner($service, $channel, $role === 'A' ? $owner : $target, false),
        default => throw new RuntimeException("unknown scenario [{$scenario}]"),
    };

    $created = false;
    Event::listen(MemberAdded::class, static function () use (&$created): void {
        $created = true;
    });

    $code = $role === 'A'
        ? app(SpaceTransactions::class)->run(app(SpaceRegistry::class)->get('default')->spaceId(), static function () use ($channelId, $payload, $perform): string {
            app(ChannelRepository::class)->lockChannelForSend(channelId: $channelId);
            signalMembershipGate($payload);

            return $perform();
        })
        : $perform();

    if ($scenario === 'add_add' && in_array($code, ['created', 'unchanged'], true)) {
        $code = $created ? MembershipTransitionCode::Created->value : MembershipTransitionCode::Unchanged->value;
    }

    return [
        'status' => 'ok',
        'code' => $code,
        'backend_pid' => $backendPid,
    ];
}

function runAdd(ChannelService $service, $channel, Actor $target, Actor $owner, bool $hold): string
{
    if ($hold) {
        signalMembershipGate(app('membership-race-payload'));
    }

    $created = false;
    Event::listen(MemberAdded::class, static function () use (&$created): void {
        $created = true;
    });

    try {
        $service->addMember(channel: $channel, actor: $target, role: MemberRole::Member, caller: $owner);

        return $created ? MembershipTransitionCode::Created->value : MembershipTransitionCode::Unchanged->value;
    } catch (MembershipTransitionException $exception) {
        return $exception->errorCode();
    } catch (ActionNotAllowedException) {
        return MembershipTransitionCode::Unauthorized->value;
    }
}

function runRemove(ChannelService $service, $channel, Actor $target, bool $hold): string
{
    if ($hold) {
        signalMembershipGate(app('membership-race-payload'));
    }

    try {
        $service->removeMember(channel: $channel, actor: $target);

        return MembershipTransitionCode::Created->value;
    } catch (MembershipTransitionException $exception) {
        return $exception->errorCode();
    } catch (ActionNotAllowedException) {
        return MembershipTransitionCode::Unauthorized->value;
    }
}

function runRole(ChannelService $service, $channel, Actor $target, bool $hold): string
{
    if ($hold) {
        signalMembershipGate(app('membership-race-payload'));
    }

    $revision = (int) ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', $target->getChatomId())
        ->value('revision');

    try {
        $service->updateRole(
            channel: $channel,
            actor: $target,
            role: MemberRole::Moderator,
            expectedRevision: $revision,
        );

        return MembershipTransitionCode::Created->value;
    } catch (MembershipTransitionException $exception) {
        return $exception->errorCode();
    } catch (ActionNotAllowedException) {
        return MembershipTransitionCode::Unauthorized->value;
    }
}

function runLastOwner(ChannelService $service, $channel, Actor $owner, bool $hold): string
{
    if ($hold) {
        signalMembershipGate(app('membership-race-payload'));
    }

    try {
        $service->removeMember(channel: $channel, actor: $owner);

        return MembershipTransitionCode::Created->value;
    } catch (MembershipTransitionException $exception) {
        return $exception->errorCode();
    } catch (ActionNotAllowedException) {
        return MembershipTransitionCode::Unauthorized->value;
    }
}

function actorStub(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Race';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * @param  array<string, mixed>  $connection
 */
function waitForMembershipGate(array $connection): void
{
    $pdo = membershipGatePdo($connection);
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($pdo->query('select id from membership_race_gate')->fetchColumn() !== false) {
            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('membership gate was not signaled');
}

/**
 * @param  array<string, mixed>  $payload
 */
function signalMembershipGate(array $payload): void
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    $pdo = membershipGatePdo($connection);
    $pdo->exec('insert into membership_race_gate (id) values (1)');
    $statement = $pdo->prepare('select pg_advisory_lock(?)');
    $statement->execute([(int) $payload['lock_key']]);
    $statement->fetch();
}

/**
 * @param  array<string, mixed>  $connection
 */
function membershipGatePdo(array $connection): PDO
{
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $connection['host'], (int) $connection['port'], $connection['database']),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $searchPath = $connection['search_path'] ?? null;

    if (is_string($searchPath) && $searchPath !== '') {
        $pdo->exec('set search_path to '.$pdo->quote($searchPath));
    }

    return $pdo;
}
