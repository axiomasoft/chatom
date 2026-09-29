<?php

declare(strict_types=1);

namespace Chatom\Configuration;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Internal\Settings\RouteSettings;

/** Temporary companion compatibility adapter; removed when companion settings migrate. */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class Config
{
    public static function routePrefix(): string
    {
        return app(RouteSettings::class)->prefix;
    }

    /** @return list<string> */
    public static function routeMiddleware(): array
    {
        return app(RouteSettings::class)->middleware;
    }

    /** @return class-string */
    public static function model(string $key): string
    {
        return config("chatom.models.{$key}");
    }

    public static function idStrategy(): string
    {
        return config('chatom.ids.default');
    }

    public static function paginationDefault(): int
    {
        return config('chatom.pagination.default_limit');
    }

    public static function paginationMax(): int
    {
        return config('chatom.pagination.max_limit');
    }
}
