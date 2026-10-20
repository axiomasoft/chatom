<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal;

use Chatom\Forum\ForumPlugin;

/** N1: a module imports a sibling module. */
final class InjectedSiblingImport
{
    public function plugin(): string
    {
        return ForumPlugin::class;
    }
}
