<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

/** Owner acknowledgement MUST follow its durable monotonic fence/cleanup commit, including on duplicate requests. */
final readonly class InvalidationReceipt
{
    public function __construct(public string $key, public string $hash, public int $watermark,
        public bool $closed, public bool $completed, public string $receiptRef) {}
}
