<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';

$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

$case = new class('matrix-send-actor') extends PackageTestCase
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

$case->boot();
config()->set('database.connections.testing', $payload['connection']);
config()->set('database.default', 'testing');
config()->set('chatom.drivers.broadcast', 'null');
DB::purge('testing');
DB::reconnect('testing');
DB::statement("set lock_timeout = '15s'");
DB::statement("set statement_timeout = '20s'");
DB::select('select set_config(?, ?, false)', ['application_name', 'chatom_matrix_send']);
$backend = (int) DB::connection('testing')->selectOne('select pg_backend_pid() as pid')->pid;

try {
    app(MessageService::class)->send(new SendMessageInput(
        channelId: $payload['channel_id'],
        sender: new TestActor($payload['sender_id']),
        body: 'must not commit',
    ));
    $result = ['status' => 'sent', 'backend_pid' => $backend];
} catch (NotAMemberException $exception) {
    $result = ['status' => 'denied', 'exception' => $exception::class, 'backend_pid' => $backend];
} catch (Throwable $exception) {
    $result = ['status' => 'failed', 'exception' => $exception::class, 'message' => $exception->getMessage(), 'backend_pid' => $backend];
}

fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
