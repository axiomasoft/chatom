<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\IncomingTarget;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;

/** Local routing only: runs inside the Chatom transaction. No network, queue or other connection. */
interface IncomingSelection
{
    /** @return list<IncomingTarget> Stable recipients captured at commit; never reselect on delivery retry. */
    public function targets(SpaceId $origin, MessageSnapshot $message): array;
}
