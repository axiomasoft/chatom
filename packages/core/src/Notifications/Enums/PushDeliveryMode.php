<?php

declare(strict_types=1);

namespace Chatom\Notifications\Enums;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum PushDeliveryMode: string
{
    case Durable = 'durable';
    case LegacyAfterCommit = 'legacy_after_commit';
}
