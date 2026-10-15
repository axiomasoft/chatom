<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

/** N3: core knows a module by a class-string. */
final class InjectedModuleString
{
    public function forum(): bool
    {
        return class_exists('Chatom\\Forum\\ForumPlugin');
    }
}
