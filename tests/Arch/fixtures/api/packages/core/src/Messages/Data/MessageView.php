<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Data;

use Packman\Attributes\Api;

/** @template-covariant T of object */
#[Api(since: '1.0')]
final readonly class MessageView
{
    /** @param array<string, list<T>>|array{count?: int, me?: bool, payload?: list<T>} $meta */
    public function __construct(public string $id, public array $meta = []) {}
}
