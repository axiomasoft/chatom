<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

/**
 * Who may receive the bytes. An integration endpoint has no viewer.
 */
enum EventAudience: string
{
    case Shared = 'shared';
    case Viewer = 'viewer';
    case Presence = 'presence';
    case Process = 'process';
}
