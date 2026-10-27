<?php

declare(strict_types=1);

namespace Chatom\Search\Enums;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ProjectionMutationKind: string
{
    case Upsert = 'upsert';
    case Delete = 'delete';
}
