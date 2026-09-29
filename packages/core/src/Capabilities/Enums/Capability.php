<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Enums;

use Chatom\Attributes\Api;

/**
 * Optional product capabilities whose read/write paths must stay absent-safe (P03.5).
 */
#[Api(since: '1.0')]
enum Capability: string
{
    case Attachments = 'attachments';
    case Reactions = 'reactions';
    case Pins = 'pins';
    case ExtensionChildStorage = 'extension_child_storage';
}
