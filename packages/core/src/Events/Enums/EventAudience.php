<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

use Chatom\Attributes\Spi;

/**
 * Who may receive the bytes. An integration endpoint has no viewer.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum EventAudience: string
{
    case Shared = 'shared';
    case Viewer = 'viewer';
    case Presence = 'presence';
    case Process = 'process';
}
