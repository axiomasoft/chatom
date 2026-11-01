<?php

declare(strict_types=1);

use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Delivery\DeliverySubmission;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadPolicy;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use Chatom\Tests\Fixtures\AgenToolsChatom\PlatformIntakeFixture;

require $argv[1];
require_once __DIR__.'/ContractDoubles.php';
require_once __DIR__.'/PlatformIntakeFixture.php';
$host = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), $argv[2]);
$context = ExecutionContext::fromHost($host, $host->context()->session, 'chatom.delivery', new Correlation('restarted-worker', 'recovery'));
$deliveries = new DeliveryRepository($host->environment, static function (ExecutionContext $context, Ref $source): void {
    $context->identity->tenant->assertSame($source->tenant);
});
$claim = $deliveries->claim($context, $argv[3], 1000);

if ($claim === null) {
    throw new RuntimeException('NO_DURABLE_DELIVERY');
}
$keyFile = $argv[5];
$store = new FileEncryptedPayloadStore($argv[4], static function (Ref $key) use ($keyFile): string {
    $bytes = file_get_contents($keyFile);

    if (! is_string($bytes)) {
        throw new RuntimeException('TEST_KEY_UNAVAILABLE');
    }

    return $bytes;
});
$policy = new class($deliveries, $claim->submission, $claim->token()) implements PayloadPolicy
{
    public function __construct(private DeliveryRepository $deliveries,
        private DeliverySubmission $proposal, private string $token) {}

    public function authorize(ExecutionContext $context, PayloadDescriptor $payload, string $operation): Ref
    {
        $this->proposal->payload->assertSame($payload->ref);
        $this->deliveries->assertCurrent($context, $this->proposal, $this->token);

        return new Ref($context->identity->tenant, 'worker:payload-decision');
    }
};
$payloads = new PayloadRepository($host->environment, $policy, $store);
$bytes = $payloads->dereference($context, $claim->submission->payload);
echo json_encode(['payload_hash' => hash('sha256', $bytes), 'key' => $claim->submission->key,
    'epoch' => $claim->epoch, 'pid' => $host->pdo->query('select pg_backend_pid()')->fetchColumn()], JSON_THROW_ON_ERROR)."\n";
exit(73); // Die after actual recovery/decryption and before sending or acknowledging destination work.
