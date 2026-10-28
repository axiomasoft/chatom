<?php

declare(strict_types=1);

namespace Chatom\Audit\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Audit\Data\AuditId;

/** Mints invocation identities before entering a transaction that may retry. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface AuditIds
{
    public function generate(): AuditId;
}
