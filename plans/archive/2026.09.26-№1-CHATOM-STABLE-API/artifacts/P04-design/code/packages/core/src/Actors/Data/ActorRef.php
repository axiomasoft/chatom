<?php

declare(strict_types=1);

namespace Chatom\Actors\Data;

use Chatom\Attributes\Api;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Stringable;

/**
 * Typed actor identity (PLAN2.D31): a registered actor-type alias (not a FQCN) plus that type's id.
 * `user:1` and `bot:1` are different actors. Wire form: {"type": "...", "id": "..."} and "type:id".
 */
#[Api(since: '1.0')]
final readonly class ActorRef implements Stringable
{
    private const TYPE = '/^[a-z][a-z0-9_-]{0,31}$/';

    private function __construct(public string $type, public string $id) {}

    public static function of(string $type, string|int $id): self
    {
        $id = (string) $id;
        if (preg_match(self::TYPE, $type) !== 1) {
            throw InvalidCommandException::field(self::class, 'type', 'must match '.self::TYPE);
        }
        if ($id === '' || strlen($id) > 64) {
            throw InvalidCommandException::field(self::class, 'id', 'must be 1..64 bytes');
        }

        return new self($type, $id);
    }

    /** Parses "type:id" (the id may itself contain ':'). */
    public static function parse(string $ref): self
    {
        $at = strpos($ref, ':');
        if ($at === false) {
            throw InvalidCommandException::field(self::class, 'type', 'missing in "'.$ref.'"');
        }

        return self::of(substr($ref, 0, $at), substr($ref, $at + 1));
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    public function __toString(): string
    {
        return $this->type.':'.$this->id;
    }
}
