<?php

declare(strict_types=1);

namespace Chatom\Configuration\Testing;

use Chatom\Attributes\Api;
use Chatom\Configuration\Internal\Services\DefinitionsReset;
use Illuminate\Container\Container;

/**
 * Change chatom configuration inside a test after the application booted. chatom compiles its config
 * once per application, so a bare config([...]) after boot has no effect; these helpers write the config
 * and drop the compiled definitions so the next resolution sees the new values (invalid values throw).
 */
#[Api(since: '1.0')]
final class ChatomConfig
{
    /** @param array<string, mixed> $values dotted key => value, as for config([...]) */
    public static function override(array $values): void
    {
        $app = Container::getInstance();
        $app->make('config')->set($values);
        $app->make(DefinitionsReset::class)->reset();
    }

    public static function set(string $key, mixed $value): void
    {
        self::override([$key => $value]);
    }
}
