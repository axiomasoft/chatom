<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Data\MessageSnapshot;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PersistedMessage
{
    public function __construct(public MessageSnapshot $message) {}
}
