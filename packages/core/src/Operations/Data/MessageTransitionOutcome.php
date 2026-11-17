<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Messages\Models\Message;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageTransitionOutcome
{
    public function __construct(
        public string $code,
        public ?Message $message = null,
    ) {}
}
