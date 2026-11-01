<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\TranscriptServiceProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Fixtures\AgenToolsChatom\BridgeOwnerContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
require __DIR__.'/BridgeContractDoubles.php';

// Independent server backend in a positively identified disposable DB. No migrations in this worker.
TestDatabaseGuard::assertSafeForDestructiveWork(TestDatabaseGuard::connectionConfigFromEnvironment());
$case = new class('agentools-delivery-worker') extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, TranscriptServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [HumanProvider::class, AssistantProvider::class]);
        $app['config']->set('chatom.drivers.broadcast', 'null');
    }

    public function boot(): Application
    {
        return $this->createApplication();
    }
};
$app = $case->boot();
$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$owner = new BridgeOwnerContractDouble;
$transcript = new OwnerContractsDouble;
foreach ([IncomingSelection::class, IncomingInbox::class, OwnerDeliveryGate::class] as $contract) {
    $app->instance($contract, $owner);
}
foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
    $app->instance($contract, $transcript);
}
$intent = new DeliveryIntent(null, SpaceId::from('default'), ChannelId::from($input['channel']), 'response-1',
    ResponseIdentity::fromArray($input['response']), MessageDocument::fromArray($input['content']),
    IncomingInput::fromArray($input['input']), 'policy-v1');
$owner->store($intent);
$transcript->attest($intent->space, $intent->destination, ActorRef::of('agentools', $intent->response->assistant), $intent->response, $intent->content);
$pid = DB::selectOne('select pg_backend_pid() as pid')->pid;
DB::statement("set lock_timeout = '15s'");
echo json_encode(['ready' => true, 'pid' => $pid], JSON_THROW_ON_ERROR)."\n";
$deadline = microtime(true) + 15;
while (! is_file($argv[2])) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('BARRIER_TIMEOUT');
    }
    usleep(10000);
}

try {
    $receipt = app(OutgoingDelivery::class)->deliver($intent, 'fence-1');
    echo json_encode(['pid' => $pid, 'status' => $receipt->receipt->value, 'message' => $receipt->message->id], JSON_THROW_ON_ERROR)."\n";
} catch (BridgeFailure $failure) {
    echo json_encode(['pid' => $pid, 'status' => $failure->reason], JSON_THROW_ON_ERROR)."\n";
}
