<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

/** A command that may require an existing receipt instead of running domain work. */
interface CommittedReceiptCommand
{
    public function requiresCommittedReceipt(): bool;
}
