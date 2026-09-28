<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Enums;

/**
 * Optional product capabilities whose read/write paths must stay absent-safe (P03.5).
 */
enum Capability: string
{
    case Attachments = 'attachments';
    case Reactions = 'reactions';
    case Pins = 'pins';
    case ExtensionChildStorage = 'extension_child_storage';
}
