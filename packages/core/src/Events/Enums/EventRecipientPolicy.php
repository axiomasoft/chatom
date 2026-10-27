<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/** Authorization policy, independent of the legacy wire audience classification. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum EventRecipientPolicy: string
{
    case Channel = 'channel-v1';
    case Actor = 'actor-private-v1';
    case Moderators = 'channel-moderators-v1';
}
