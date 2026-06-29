<?php

declare(strict_types=1);

namespace Chatom\Panels;

/**
 * The built-in default panel: shared-schema chatom_* tables (no prefix), the
 * application's user model as participants, and the messaging channel type.
 * Every install ships with this panel registered so the core works out of the
 * box (D12).
 */
final class DefaultChatPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('default')
            ->channelType('messaging');
    }
}
