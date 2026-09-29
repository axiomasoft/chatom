<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "message send actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('message-send-actor') extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);
        LegacyRegistration::stage($app, StageDefinition::make('test.race-hold')->for('message.send')->in(Phase::Project)->effects(Effects::Db)->handledBy(MessageRaceHoldStage::class));
    }

    public function boot(): Application
    {
        return $this->createApplication();
    }
};

$app = $case->boot();
$app->instance('message-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runMessageSendActor($payload), JSON_THROW_ON_ERROR)."\n");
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
function runMessageSendActor(array $payload): array
{
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    config()->set('database.connections.testing', $connection);
    config()->set('database.default', 'testing');
    config()->set('chatom.drivers.broadcast', 'null');
    DB::purge('testing');
    DB::reconnect('testing');
    DB::statement("set lock_timeout = '15s'");
    DB::statement("set statement_timeout = '20s'");

    $role = (string) $payload['role'];
    $pdo = MessageRaceHoldStage::pdo($connection);
    $backend = (int) DB::connection('testing')->selectOne('select pg_backend_pid() as pid')->pid;

    if ($role === 'B') {
        MessageRaceHoldStage::waitForGate($pdo);
    }

    $sender = new class((string) $payload['sender_id']) implements Actor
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

    try {
        $message = app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $payload['channel_id'],
            sender: $sender,
            body: 'race-body',
            clientMessageId: 'race-key',
        ));
    } catch (ReceiptContentionException $exception) {
        return [
            'status' => 'retry',
            'sqlstate' => $exception->sqlstate,
            'backend_pid' => $backend,
            'message_id' => null,
            'message' => $exception->getMessage(),
        ];
    }

    return [
        'status' => 'ok',
        'sqlstate' => null,
        'backend_pid' => $backend,
        'message_id' => (string) $message->getKey(),
        'messages' => Message::query()->count(),
        'outbox' => OutboxMessage::query()->count(),
        'receipts' => IdempotencyReceipt::query()->count(),
        'message' => null,
    ];
}
