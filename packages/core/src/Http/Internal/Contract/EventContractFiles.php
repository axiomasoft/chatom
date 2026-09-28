<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

/**
 * JSON Schema files for the D22 event envelope and per-family data objects.
 */
final class EventContractFiles
{
    public static function directory(): string
    {
        return dirname(__DIR__, 4).'/resources/contracts/events';
    }

    public static function schema(string $name): string
    {
        return self::directory().'/'.$name.'.json';
    }
}
