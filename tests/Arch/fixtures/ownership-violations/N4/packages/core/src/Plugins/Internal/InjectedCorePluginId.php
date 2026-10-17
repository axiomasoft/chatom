<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

/** N4: core names the plugin id of a module. */
final class InjectedCorePluginId
{
    public function active(array $modules): bool
    {
        return in_array('chatom.webhooks', $modules, true);
    }
}
