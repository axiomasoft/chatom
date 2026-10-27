<?php

declare(strict_types=1);

namespace Chatom\Events\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Events\EventDelivery;
use Chatom\Outbox\Data\DeliveryResult;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface IntegrationEventHandler
{
    /** At least once, outside the producer transaction, after a current recipient authorization check. */
    public function deliver(EventDelivery $event): DeliveryResult;
}
