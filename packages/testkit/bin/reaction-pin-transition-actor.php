<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Events\MessagePinned;
use Chatom\Pins\Exceptions\PinTransitionException;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Exceptions\ReactionTransitionException;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "reaction pin transition actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('reaction-pin-transition-actor') extends PackageTestCase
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
$app->instance('reaction-pin-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runReactionPinTransitionActor($payload), JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    $code = match (true) {
        $exception instanceof ReactionTransitionException => $exception->errorCode(),
        $exception instanceof PinTransitionException => $exception->errorCode(),
        default => 'failed',
    };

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
function runReactionPinTransitionActor(array $payload): array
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
    $messageId = (string) $payload['message_id'];
    $actorId = (string) $payload['actor_id'];

    if ($role === 'B') {
        waitForReactionPinGate($connection);
    }

    $message = Message::query()->find($messageId) ?? throw new RuntimeException('message missing for race');
    $actor = actorStub($actorId);
    $created = false;
    $onCreated = static function () use (&$created): void {
        $created = true;
    };
    Event::listen(ReactionAdded::class, $onCreated);
    Event::listen(MessagePinned::class, $onCreated);

    $perform = static fn (): string => match ($scenario) {
        'reaction_add_add' => runReactionAdd($message, $actor, hold: false),
        'reaction_add_remove' => $role === 'A'
            ? runReactionRemove($message, $actor, hold: false)
            : runReactionAdd($message, $actor, hold: false),
        'pin_pin' => runPin($message, $actor, hold: false),
        'pin_unpin' => $role === 'A'
            ? runUnpin($message, $actor, hold: false)
            : runPin($message, $actor, hold: false),
        default => throw new RuntimeException("unknown scenario [{$scenario}]"),
    };

    $code = $role === 'A'
        ? app(SpaceTransactions::class)->run(app(SpaceRegistry::class)->get('default')->spaceId(), static function () use ($message, $payload, $perform): string {
            app(ChannelRepository::class)->lockChannelForSend(channelId: (string) $message->getAttribute('channel_id'));
            signalReactionPinGate($payload);

            return $perform();
        })
        : $perform();

    // The operation's events wait for the outer transaction used by actor A.
    // Classify duplicate creation after that commit, retaining the event proof.
    if (in_array($scenario, ['reaction_add_add', 'pin_pin'], true)) {
        $code = $created ? 'created' : 'unchanged';
    }

    return [
        'status' => 'ok',
        'code' => $code,
        'backend_pid' => $backendPid,
    ];
}

function runReactionAdd(Message $message, Actor $actor, bool $hold): string
{
    if ($hold) {
        signalReactionPinGate(app('reaction-pin-race-payload'));
    }

    $created = false;
    Event::listen(ReactionAdded::class, static function () use (&$created): void {
        $created = true;
    });

    app(ReactionService::class)->add($message, $actor, '👍');

    return $created ? ReactionTransitionCode::Created->value : ReactionTransitionCode::Unchanged->value;
}

function runReactionRemove(Message $message, Actor $actor, bool $hold): string
{
    if ($hold) {
        signalReactionPinGate(app('reaction-pin-race-payload'));
    }

    app(ReactionService::class)->remove($message, $actor, '👍');

    return ReactionTransitionCode::Created->value;
}

function runPin(Message $message, Actor $actor, bool $hold): string
{
    if ($hold) {
        signalReactionPinGate(app('reaction-pin-race-payload'));
    }

    $created = false;
    Event::listen(MessagePinned::class, static function () use (&$created): void {
        $created = true;
    });

    app(PinService::class)->pin($message, $actor);

    return $created ? PinTransitionCode::Created->value : PinTransitionCode::Unchanged->value;
}

function runUnpin(Message $message, Actor $actor, bool $hold): string
{
    if ($hold) {
        signalReactionPinGate(app('reaction-pin-race-payload'));
    }

    app(PinService::class)->unpin($message, $actor);

    return PinTransitionCode::Created->value;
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
function waitForReactionPinGate(array $connection): void
{
    $pdo = reactionPinGatePdo($connection);
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($pdo->query('select id from reaction_pin_race_gate')->fetchColumn() !== false) {
            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('reaction pin gate was not signaled');
}

/**
 * @param  array<string, mixed>  $payload
 */
function signalReactionPinGate(array $payload): void
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    $pdo = reactionPinGatePdo($connection);
    $pdo->exec('insert into reaction_pin_race_gate (id) values (1)');
    $statement = $pdo->prepare('select pg_advisory_lock(?)');
    $statement->execute([(int) $payload['lock_key']]);
    $statement->fetch();
}

/**
 * @param  array<string, mixed>  $connection
 */
function reactionPinGatePdo(array $connection): PDO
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
