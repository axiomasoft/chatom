<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Data\DeliveryIntent;

/** PROPOSED external boundary; no confirmed AgenTools/Loqum API signature.
 * Attest exact response version/hash, media identity, explicit portions, evidence revision,
 * receipt dedup and current source/policy/expiry/fence. Server estimates cannot attest played.
 */
interface EvidenceOwner
{
    public function assertCurrent(DeliveryIntent $intent, DeliveryEvidence $evidence, string $fence): void;
}
