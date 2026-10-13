<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Operations\Enums\ReceiptCode;

/** An earlier committed run of the same receipt: its code and the resource it recorded. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ReceiptReplay
{
    public function __construct(
        public ReceiptCode $code,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
    ) {}
}
