<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Attributes\Api;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Stringable;

/**
 * Channel identifier, independent of the space's IdStrategy (bigint, uuid7 and ulid all travel as strings).
 * SpaceId and MessageId are the same shape (copy, change the class name).
 */
#[Api(since: '1.0')]
final readonly class ChannelId implements Stringable
{
    private function __construct(public string $value) {}

    public static function from(string|int $value): self
    {
        $value = (string) $value;
        if ($value === '' || strlen($value) > 64 || trim($value) !== $value) {
            throw InvalidCommandException::field(self::class, 'value', 'must be 1..64 bytes without surrounding whitespace');
        }

        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
