<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\DeliveryIntent;

/** Proposed adapter translation seam, NOT AgenTools DeliveryPort or an implemented owner persistence service. */
interface OwnerDeliveryGate
{
    /**
     * Verify durable immutable intent key/hash/ref/version/destination, current policy, unexpired payload and live
     * owner claim/fence/cancellation. Check again inside Chatom Reauthorize. Owner must retain unknown/delivered
     * evidence across cancellation and crashes, and reconcile/retry the SAME stored response, never regenerate.
     * This check alone cannot promise cross-database atomic cancellation vs destination commit.
     * It must be safe in Reauthorize: authorization reads only, no owner state mutation, generation or dispatch.
     */
    public function assertCurrent(DeliveryIntent $intent, string $fence): void;
}
