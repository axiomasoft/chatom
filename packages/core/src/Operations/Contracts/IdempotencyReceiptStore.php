<?php

declare(strict_types=1);

namespace Chatom\Operations\Contracts;

use Chatom\Operations\Data\ReceiptCompletion;
use Chatom\Operations\Data\ReceiptIntent;
use Chatom\Operations\Data\ReceiptResult;
use Chatom\Operations\Models\IdempotencyReceipt;
use Chatom\Spaces\Space;
use Closure;

/**
 * Connection-bound claim, finalize and replay for one D19 receipt.
 * The store joins the caller's space transaction when one is already open.
 */
interface IdempotencyReceiptStore
{
    /**
     * @param  Closure(IdempotencyReceipt):ReceiptCompletion  $work
     */
    public function execute(
        Space $space,
        ReceiptIntent $intent,
        Closure $work,
        ?string $isolation = null,
    ): ReceiptResult;
}
