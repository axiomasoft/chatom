<?php

declare(strict_types=1);

use Chatom\Actors\Internal\Http\Resolvers\IdActor;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "message edit race actor payload is required\n");
    exit(2);
}

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('message-edit-race-actor') extends PackageTestCase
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
$app->instance('message-race-payload', $payload);

try {
    fwrite(STDOUT, json_encode(runMessageEditRaceActor($payload), JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'failed',
        'code' => $exception instanceof MessageTransitionException ? $exception->errorCode() : null,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function runMessageEditRaceActor(array $payload): array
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
    $space = app(SpaceRegistry::class)->get('default');
    $messages = app(MessageRepository::class);
    $channelId = (string) $payload['channel_id'];
    $messageId = (string) $payload['message_id'];
    $expectedRevision = (int) $payload['expected_revision'];
    $body = 'edited-by-'.$role;

    if ($role === 'B') {
        MessageRaceHoldStage::waitForGate($pdo);
    }

    try {
        if ($role === 'A') {
            $result = app(SpaceTransactions::class)->run($space->spaceId(), function () use (
                $messages,
                $channelId,
                $messageId,
                $expectedRevision,
                $body,
                $space,
                $payload,
            ) {
                $context = $messages->lockMessageTransition(
                    channelId: $channelId,
                    messageId: $messageId,
                    space: $space->getId(),
                );
                MessageRaceHoldStage::signalAndWait($payload);

                return $messages->transitionMessageUpdate(
                    context: $context,
                    attributes: ['body' => $body, 'edited_at' => now()],
                    expectedRevision: $expectedRevision,
                );
            });

            return [
                'status' => 'ok',
                'code' => $result->code->value,
                'backend_pid' => $backend,
                'revision' => $result->message?->revision,
            ];
        }

        $current = $messages->find(id: $messageId, space: $space->getId());
        $message = app(MessageService::class)->edit(
            message: $current,
            data: new EditMessageInput(body: $body, expectedRevision: $expectedRevision),
            actor: new IdActor((string) $current->sender_id),
        );

        return [
            'status' => 'ok',
            'code' => MessageTransitionCode::Created->value,
            'backend_pid' => $backend,
            'revision' => (int) $message->revision,
        ];
    } catch (MessageTransitionException $exception) {
        return [
            'status' => 'ok',
            'code' => $exception->errorCode(),
            'backend_pid' => $backend,
            'revision' => null,
        ];
    }
}
