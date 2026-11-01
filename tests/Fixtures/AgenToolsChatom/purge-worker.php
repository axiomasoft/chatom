<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\TranscriptServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Fixtures\AgenToolsChatom\BridgeOwnerContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
require __DIR__.'/BridgeContractDoubles.php';

$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

// Independent server backend in a positively identified disposable DB. No migrations in this worker.
TestDatabaseGuard::assertSafeForDestructiveWork(TestDatabaseGuard::connectionConfigFromEnvironment());
$case = new class('agentools-delivery-worker') extends PackageTestCase
{
    public bool $webhooksOnly = false;

    protected function chatomProviders(): array
    {
        return $this->webhooksOnly
            ? [ChatomServiceProvider::class, WebhooksServiceProvider::class]
            : [ChatomServiceProvider::class, TranscriptServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', $this->webhooksOnly
            ? [HumanProvider::class] : [HumanProvider::class, AssistantProvider::class]);
        $app['config']->set('chatom.drivers.broadcast', 'null');
    }

    public function boot(): Application
    {
        return $this->createApplication();
    }
};
$case->webhooksOnly = ($input['webhooks_only'] ?? false) === true;
$app = $case->boot();
$owner = new BridgeOwnerContractDouble;
$transcript = new OwnerContractsDouble;
foreach ([IncomingSelection::class, IncomingInbox::class, OwnerDeliveryGate::class] as $contract) {
    $app->instance($contract, $owner);
}
foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
    $app->instance($contract, $transcript);
}
$model = Message::query()->findOrFail($input['message_id']);
DB::statement("set lock_timeout = '15s'");
echo json_encode(['ready' => true, 'pid' => DB::selectOne('select pg_backend_pid() as pid')->pid], JSON_THROW_ON_ERROR)."\n";
$deadline = microtime(true) + 15;
while (! is_file($argv[2])) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('BARRIER_TIMEOUT');
    }
    usleep(10000);
}
app(MessageService::class)->purge($model);
echo json_encode(['purged' => true], JSON_THROW_ON_ERROR)."\n";
