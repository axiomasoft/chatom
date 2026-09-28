<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Illuminate\Database\Eloquent\Model;

/** Preserves the durable actor key used by version-1 idempotency receipts. */
final readonly class ReceiptActorNamespace
{
    /** @return array{namespace: string, id: string} */
    public static function for(Actor $actor): array
    {
        // PHP includes a NUL byte in anonymous-class names. PostgreSQL text
        // cannot store that byte, so encode it before persisting the key.
        $namespace = $actor instanceof Model
            ? $actor->getMorphClass()
            : str_replace("\0", '\\0', $actor::class);
        $id = (string) $actor->getChatomId();

        if ($namespace === '' || $id === '') {
            throw ReceiptIntentException::forMessage('Receipt actor namespace and id must not be empty.');
        }

        return ['namespace' => $namespace, 'id' => $id];
    }
}
