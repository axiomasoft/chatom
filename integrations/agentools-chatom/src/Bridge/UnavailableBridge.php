<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;

final class UnavailableBridge implements IncomingInbox, IncomingSelection, OwnerDeliveryGate
{
    public function targets(SpaceId $origin, MessageSnapshot $message): array
    {
        return [];
    }

    public function accept(IncomingInput $input): InboxAcceptance
    {
        throw new BridgeFailure('OWNER_UNAVAILABLE');
    }

    public function assertCurrent(DeliveryIntent $intent, string $fence): void
    {
        throw new BridgeFailure('OWNER_UNAVAILABLE');
    }
}
