<?php

declare(strict_types=1);

namespace Chatom\Attributes;

/** Direction of an extension SPI type: a plugin calls it or implements it. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum SpiKind: string
{
    case Call = 'call';

    case Implement = 'implement';
}
