<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;

/** Adapter-owned translation seam; NO confirmed AgenTools inbox method/signature is claimed. */
interface IncomingInbox
{
    /**
     * Durable key/hash acceptance; changed hash conflicts. Repeated initial release/restore must reuse the accepted
     * message/assistant Turn, not start generation again. Owner must authorize current tenant/policy and source refs.
     * No generation runs in this call. An uncommitted/pending acceptance MUST throw instead of acknowledging.
     */
    public function accept(IncomingInput $input): InboxAcceptance;
}
