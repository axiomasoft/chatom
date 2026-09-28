<?php

declare(strict_types=1);

namespace Chatom\Actors;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Illuminate\Database\Eloquent\Model;

/**
 * The Actor half of a D19 receipt key. Eloquent participants use their morph
 * class. Any other Chatable uses its concrete class, so two types that share
 * a numeric id do not share a receipt.
 */
final readonly class ActorIdentity
{
    public function __construct(
        public string $namespace,
        public string $id,
    ) {}

    public static function from(Chatable $actor): self
    {
        // PHP includes a NUL byte in anonymous-class names. PostgreSQL text
        // cannot store that byte, so encode it before persisting an identity.
        $namespace = $actor instanceof Model
            ? $actor->getMorphClass()
            : str_replace("\0", '\\0', $actor::class);
        $id = (string) $actor->getChatomId();

        if ($namespace === '' || $id === '') {
            throw new ReceiptIntentException('Receipt actor namespace and id must not be empty.');
        }

        return new self($namespace, $id);
    }
}
