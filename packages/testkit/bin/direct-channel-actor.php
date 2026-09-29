<?php

declare(strict_types=1);

use Chatom\Actors\Internal\Http\Resolvers\IdActor;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';

/** @var array<string, mixed> $payload */
$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
unlink($argv[1]);

$case = new class('direct-channel-actor') extends PackageTestCase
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

try {
    /** @var array<string, mixed> $connection */
    $connection = $payload['connection'];
    config()->set('database.connections.testing', $connection);
    config()->set('database.default', 'testing');
    DB::purge('testing');
    DB::reconnect('testing');
    DB::statement("set application_name = 'chatom_direct_".$payload['role']."'");
    DB::statement("set lock_timeout = '15s'");

    $pdo = MessageRaceHoldStage::pdo($connection);
    $gate = $pdo->prepare('insert into direct_race_gate (id) values (?)');
    $gate->execute([$payload['role'] === 'A' ? 1 : 2]);
    $hold = $pdo->prepare('select pg_advisory_lock_shared(?)');
    $hold->execute([(int) $payload['lock_key']]);

    $channel = app(ChannelService::class)->direct(
        new IdActor((string) $payload['actor_a']),
        new IdActor((string) $payload['actor_b']),
    );

    fwrite(STDOUT, json_encode([
        'status' => 'ok',
        'channel_id' => (string) $channel->getKey(),
        'backend_pid' => (int) DB::selectOne('select pg_backend_pid() as pid')->pid,
    ], JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'failed',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n");
    exit(1);
}
