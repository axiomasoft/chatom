<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;

/** PROPOSED translation seam, NOT a confirmed AgenTools API. Receiver persists a max watermark/closed latch.
 * completed=true confirms this dependency has finished its policy-authorized invalidation/erasure, not merely queued it.
 * Source owner fences inbox claims, hydration, persisted responses and publication; other dependencies erase or
 * invalidate their own copies. No cross-DB transaction: retry the same key/hash after a lost acknowledgement.
 */
interface SourceInvalidator
{
    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt;
}
