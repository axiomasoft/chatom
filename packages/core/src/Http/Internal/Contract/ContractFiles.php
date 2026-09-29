<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

/**
 * On-disk JSON Schema 2020-12 / OpenAPI 3.1.1 files. Tests and generators read
 * these; JsonResource remains the live serializer that must satisfy them.
 */
final class ContractFiles
{
    public static function directory(): string
    {
        return dirname(__DIR__, 4).'/resources/contracts';
    }

    public static function schema(string $name): string
    {
        return self::directory().'/json-schema/'.$name.'.json';
    }

    public static function openApi(): string
    {
        return self::directory().'/openapi.json';
    }
}
