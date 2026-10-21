<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Composition;

/** Worker scripts that exercise core implementation details in the root composition suite. */
final class Workers
{
    public static function bin(string $file): string
    {
        return __DIR__.'/bin/'.$file;
    }
}
