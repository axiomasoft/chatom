<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Enums;

use Chatom\Attributes\Spi;

#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
enum Status: string
{
    case Sent = 'sent';
}
