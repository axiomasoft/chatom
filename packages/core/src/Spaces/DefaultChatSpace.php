<?php

declare(strict_types=1);

namespace Chatom\Spaces;

/**
 * The built-in default space: shared-schema chatom_* tables (no prefix), the
 * application's user model as participants, and the messaging channel type.
 * Every install ships with this space registered so the core works out of the
 * box (D12).
 */
final class DefaultChatSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('default')
            ->channelType('messaging');
    }
}
