<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Contracts\Chatable;
use Chatom\Exceptions\Operations\ReceiptIntentException;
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
        $namespace = $actor instanceof Model ? $actor->getMorphClass() : $actor::class;
        $id = (string) $actor->getChatomId();

        if ($namespace === '' || $id === '') {
            throw new ReceiptIntentException('Receipt actor namespace and id must not be empty.');
        }

        return new self($namespace, $id);
    }
}
