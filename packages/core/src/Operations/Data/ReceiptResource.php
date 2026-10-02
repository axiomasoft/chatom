<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Attributes\Spi;

/** The resource a committed plugin operation produced, e.g. ('forum_topic', '01J…'). */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class ReceiptResource
{
    public function __construct(
        public ?string $type = null,
        public ?string $id = null,
    ) {}
}
