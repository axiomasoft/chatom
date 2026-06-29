<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

/**
 * Server-acceptance status of a message.
 *
 * Flat string-backed enum (no state-machine dependency yet). Per-recipient
 * delivered/read is derived from member read cursors, not from this column.
 */
enum MessageStatus: string
{
    case Sending = 'sending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
}
