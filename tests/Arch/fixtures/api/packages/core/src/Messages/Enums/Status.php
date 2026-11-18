<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
enum Status: string
{
    case Sent = 'sent';
}
