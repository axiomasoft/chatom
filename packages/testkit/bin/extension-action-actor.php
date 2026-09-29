<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\CounterData;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\ExtensionRaceHoldHandler;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "action actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('extension-action-actor') extends PackageTestCase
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
$app->instance('extension-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runExtensionActionActor($payload), JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'failed',
        'sqlstate' => $exception instanceof ReceiptContentionException ? $exception->sqlstate : null,
        'backend_pid' => null,
        'count' => null,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function runExtensionActionActor(array $payload): array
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

    $definition = new ExtensionTypeDefinition(
        slug: 'test.counter',
        version: 1,
        payload: CounterData::class,
        interactive: true,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        referencePolicy: ExtensionTypeDefinition::POLICY_BOTH,
        handler: ExtensionRaceHoldHandler::class,
        nodeKind: ExtensionTypeDefinition::NODE_BLOCK,
        model: CounterExtension::class,
    );
    $registry = app(ExtensionRegistry::class);
    app()->instance(ExtensionRegistry::class, new ExtensionRegistry([...$registry->all(), 'test.counter' => $definition]));

    $role = (string) $payload['role'];
    DB::select('select set_config(?, ?, false)', ['application_name', 'chatom_extension_'.$role]);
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

    $message = Message::query()->findOrFail((string) $payload['message_id']);

    try {
        $state = app(ExtensionActionService::class)->act(
            message: $message,
            instanceId: 'cnt-race',
            actionId: 'increment',
            value: null,
            actor: $sender,
            idempotencyKey: 'race-key',
            space: 'default',
        );
    } catch (ActionNotAllowedException $exception) {
        return ['status' => 'denied', 'backend_pid' => $backend, 'count' => null, 'message' => $exception->getMessage()];
    } catch (ReceiptContentionException $exception) {
        return [
            'status' => 'retry',
            'sqlstate' => $exception->sqlstate,
            'backend_pid' => $backend,
            'count' => null,
            'message' => $exception->getMessage(),
        ];
    }

    return [
        'status' => 'ok',
        'sqlstate' => null,
        'backend_pid' => $backend,
        'count' => $state['count'] ?? null,
        'document_label' => $state['document_label'] ?? null,
        'message' => null,
    ];
}
