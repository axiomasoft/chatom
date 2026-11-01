<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Data\IncomingInput;

/** PROPOSED external summary/context/memory boundary. Not bound by default.
 * Atomically dedup evidence hash/revision + media, check current source closure/owner fence,
 * and persist refs only under owner retention. Preserve earlier delivery facts after closure.
 * Never equate displayed/generated/unknown with played or with pedagogical completion.
 * Repeated/reordered snapshots cannot add played portions twice or regress terminal state.
 */
interface EvidenceConsumer
{
    /** Return the accepted evidence hash only AFTER durable owner commit; lost ACK is retried unchanged. */
    public function accept(IncomingInput $source, DeliveryEvidence $evidence, string $fence): string;
}
