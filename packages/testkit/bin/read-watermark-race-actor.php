<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\ReadState\Internal\Enums\ReadMarkTransitionCode;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "read watermark race actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('read-watermark-race-actor') extends PackageTestCase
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
$app->instance('read-watermark-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runReadWatermarkRaceActor($payload), JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'failed',
        'message' => $exception->getMessage(),
        'backend_pid' => (int) DB::selectOne('select pg_backend_pid() as pid')->pid,
    ], JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function runReadWatermarkRaceActor(array $payload): array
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
    $readerId = (string) $payload['reader_id'];

    if ($role === 'B') {
        waitForReadWatermarkGate($connection);
    }

    $channel = Channel::query()->find($channelId) ?? throw new RuntimeException('channel missing for race');
    $reader = watermarkActorStub($readerId);
    $service = app(ReadReceiptService::class);

    $perform = static fn (): string => match ($scenario) {
        'mark_mark' => runWatermarkMark(
            service: $service,
            channel: $channel,
            reader: $reader,
            messageId: (string) $payload['message_id'],
            hold: false,
        ),
        'high_low' => runWatermarkHighLow(
            service: $service,
            channel: $channel,
            reader: $reader,
            highMessageId: (string) $payload['high_message_id'],
            lowMessageId: (string) $payload['low_message_id'],
            hold: false,
            role: $role,
        ),
        default => throw new RuntimeException("unknown scenario [{$scenario}]"),
    };

    $created = false;
    Event::listen(MessagesRead::class, static function () use (&$created): void {
        $created = true;
    });

    $code = $role === 'A'
        ? app(SpaceTransactions::class)->run(app(SpaceRegistry::class)->get('default')->spaceId(), static function () use ($channelId, $readerId, $payload, $perform): string {
            app(ChannelRepository::class)->lockMemberForReadMark(channelId: $channelId, userId: ActorRef::of('user', $readerId));
            signalReadWatermarkGate($payload);

            return $perform();
        })
        : $perform();

    if ($scenario === 'mark_mark') {
        $code = $created ? ReadMarkTransitionCode::Created->value : ReadMarkTransitionCode::Unchanged->value;
    }

    return [
        'status' => 'ok',
        'code' => $code,
        'backend_pid' => $backendPid,
    ];
}

function runWatermarkMark(
    ReadReceiptService $service,
    Channel $channel,
    Actor $reader,
    string $messageId,
    bool $hold,
): string {
    if ($hold) {
        signalReadWatermarkGate(app('read-watermark-race-payload'));
    }

    $message = Message::query()->find($messageId) ?? throw new RuntimeException('message missing');
    $created = false;
    Event::listen(MessagesRead::class, static function () use (&$created): void {
        $created = true;
    });

    $service->markRead($channel, $reader, $message);

    return $created ? ReadMarkTransitionCode::Created->value : ReadMarkTransitionCode::Unchanged->value;
}

function runWatermarkHighLow(
    ReadReceiptService $service,
    Channel $channel,
    Actor $reader,
    string $highMessageId,
    string $lowMessageId,
    bool $hold,
    string $role,
): string {
    if ($hold) {
        signalReadWatermarkGate(app('read-watermark-race-payload'));
    }

    $messageId = $role === 'A' ? $lowMessageId : $highMessageId;
    $message = Message::query()->find($messageId) ?? throw new RuntimeException('message missing');

    $service->markRead($channel, $reader, $message);

    return ReadMarkTransitionCode::Created->value;
}

function watermarkActorStub(string $id): Actor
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
            return 'reader';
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
function waitForReadWatermarkGate(array $connection): void
{
    $pdo = MessageRaceHoldStage::pdo($connection);
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        $count = (int) $pdo->query('select count(*) from read_watermark_race_gate')->fetchColumn();

        if ($count >= 1) {
            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('read watermark race gate was not signaled');
}

/**
 * @param  array<string, mixed>  $payload
 */
function signalReadWatermarkGate(array $payload): void
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    $pdo = MessageRaceHoldStage::pdo($connection);
    $pdo->exec('insert into read_watermark_race_gate (id) values (1) on conflict do nothing');
    $statement = $pdo->prepare('select pg_advisory_lock(?)');
    $statement->execute([(int) $payload['lock_key']]);
    $statement->fetch();
}
