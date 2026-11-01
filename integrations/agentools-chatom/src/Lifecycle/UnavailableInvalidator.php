<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Lifecycle;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;

final class UnavailableInvalidator implements SourceInvalidator
{
    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        throw new BridgeFailure('OWNER_INVALIDATION_UNAVAILABLE');
    }
}
