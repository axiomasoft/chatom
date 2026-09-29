<?php

declare(strict_types=1);

namespace Chatom\Operations\Data;

use Chatom\Attributes\Spi;
use Chatom\Messages\Models\Message;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class MessageTransitionOutcome
{
    public function __construct(
        public string $code,
        public ?Message $message = null,
    ) {}
}
