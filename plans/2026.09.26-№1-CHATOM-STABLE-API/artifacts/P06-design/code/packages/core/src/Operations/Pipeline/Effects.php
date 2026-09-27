<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Chatom\Attributes\Spi;

/**
 * What a stage does besides reading. Db: writes through the operation's space connection (allowed only in
 * Lock, Persist, Project and Record). External: anything outside that database — HTTP, storage, cache,
 * queue, broadcast (never inside the transaction, so a slow or failing service cannot hold row locks).
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum Effects: string
{
    case None = 'none';
    case Db = 'db';
    case External = 'external';
}
