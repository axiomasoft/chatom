<?php

declare(strict_types=1);

namespace Chatom\Operations\Contracts;

use Chatom\Operations\Data\ReceiptCompletion;
use Chatom\Operations\Data\ReceiptIntent;
use Chatom\Operations\Data\ReceiptResult;
use Chatom\Operations\Models\OperationReceipt;
use Chatom\Spaces\Panel;
use Closure;

/**
 * Connection-bound claim, finalize and replay for one D19 receipt.
 * The store joins the caller's panel transaction when one is already open.
 */
interface OperationReceiptStore
{
    /**
     * @param  Closure(OperationReceipt):ReceiptCompletion  $work
     */
    public function execute(
        Panel $panel,
        ReceiptIntent $intent,
        Closure $work,
        ?string $isolation = null,
    ): ReceiptResult;
}
