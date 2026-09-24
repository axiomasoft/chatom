<?php

declare(strict_types=1);

namespace Chatom\Contracts\Operations;

use Chatom\Models\Operations\OperationReceipt;
use Chatom\Operations\ReceiptCompletion;
use Chatom\Operations\ReceiptIntent;
use Chatom\Operations\ReceiptResult;
use Chatom\Panels\Panel;
use Closure;

/**
 * Connection-bound claim, finalize and replay for one D19 receipt.
 * The store joins the caller's panel transaction when one is already open.
 */
interface OperationReceiptStore
{
    /**
     * @param  Closure(OperationReceipt): ReceiptCompletion  $work
     */
    public function execute(
        Panel $panel,
        ReceiptIntent $intent,
        Closure $work,
        ?string $isolation = null,
    ): ReceiptResult;
}
