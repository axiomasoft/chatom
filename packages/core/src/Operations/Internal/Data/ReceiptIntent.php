<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Services\OperationFingerprint;

/**
 * One caller attempt. The fingerprint is not part of the unique key.
 * An empty caller key is not a receipt.
 */
final readonly class ReceiptIntent
{
    public function __construct(
        public string $actorNamespace,
        public string $actorId,
        public string $operation,
        public string $targetKey,
        public string $clientKey,
        public OperationFingerprint $fingerprint,
    ) {
        foreach ([
            'actor_namespace' => $actorNamespace,
            'actor_id' => $actorId,
            'operation' => $operation,
            'target_key' => $targetKey,
            'client_key' => $clientKey,
        ] as $name => $value) {
            if ($value === '') {
                throw ReceiptIntentException::forMessage("Receipt {$name} must not be empty.");
            }
        }
    }
}
