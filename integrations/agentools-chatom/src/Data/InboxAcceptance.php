<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

/** Owner must return this only AFTER its durable inbox commit, including semantic duplicate acceptance. */
final readonly class InboxAcceptance
{
    public function __construct(public string $key, public string $hash, public string $receiptRef, public string $turnRef) {}
}
