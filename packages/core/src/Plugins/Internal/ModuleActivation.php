<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Plugins\Exceptions\InvalidPluginGraphException;

/**
 * Cross-checks `chatom.modules` against the modules the installed providers offered and `chatom.plugins.disabled`.
 * Runs on every definitions load, cached graph or not: the answer depends on config, not on the plugin classes.
 */
final class ModuleActivation
{
    /**
     * @param  list<string>  $modules  chatom.modules
     * @param  list<string>  $offered  module ids the installed module providers offered
     * @param  list<string>  $disabled  chatom.plugins.disabled
     *
     * @throws InvalidPluginGraphException
     */
    public static function assert(array $modules, array $offered, array $disabled): void
    {
        $problems = [];

        foreach (array_unique($modules) as $id) {
            if (! in_array($id, $offered, true)) {
                $problems[] = "MODULE_UNKNOWN {$id} is not offered by any installed module";
            }

            if (in_array($id, $disabled, true)) {
                $problems[] = "MODULE_DISABLED_CONFLICT {$id} is in both chatom.modules and chatom.plugins.disabled";
            }
        }

        if ($problems !== []) {
            throw InvalidPluginGraphException::fromProblems($problems);
        }
    }
}
