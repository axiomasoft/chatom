<?php

declare(strict_types=1);

namespace Chatom\Search\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Search\Contracts\SearchProjectionSink;
use InvalidArgumentException;
use ReflectionClass;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchProjectionDefinition
{
    /** @param class-string<SearchProjectionSink> $handler */
    public function __construct(public string $destinationId, public string $handler, public int $schemaVersion)
    {
        if ($destinationId === '' || strlen($destinationId) > 128 || preg_match('/^[a-zA-Z0-9._:-]+$/D', $destinationId) !== 1
            || $schemaVersion < 1 || ! self::validHandler($handler)) {
            throw new InvalidArgumentException('SEARCH_PROJECTION_SINK_REQUIRED');
        }
    }

    private static function validHandler(string $handler): bool
    {
        return is_a($handler, SearchProjectionSink::class, true) && new ReflectionClass($handler)->isInstantiable();
    }
}
