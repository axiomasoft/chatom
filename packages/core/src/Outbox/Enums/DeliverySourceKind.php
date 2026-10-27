<?php

declare(strict_types=1);

namespace Chatom\Outbox\Enums;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum DeliverySourceKind: string
{
    case Event = 'event';
    case Audit = 'audit';
}
