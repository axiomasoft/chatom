<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/**
 * What a stage does besides reading. Db: uses the operation's space connection. Core Lock stages may only
 * read/acquire locks; Persist is the core write. Contributed Db stages run in Project/Record inside receipt
 * work, so a failed receipt cannot commit their writes. External: HTTP, storage, cache,
 * queue, broadcast (never inside the transaction, so a slow or failing service cannot hold row locks).
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum Effects: string
{
    case None = 'none';
    case Db = 'db';
    case External = 'external';
}
