<?php

declare(strict_types=1);

namespace Chatom\Schema;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Schema\Contracts\IdStrategy;
use InvalidArgumentException;

/**
 * Resolves a primary-key strategy by its config key (uuid7|ulid|bigint).
 * Falls back to chatom.ids.default when no key is supplied; the key→class map
 * lives in chatom.ids.strategies, and instances come from the container so
 * strategies may declare their own dependencies later.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class IdStrategyResolver
{
    public function __construct(private IdStrategySettings $ids) {}

    public function resolve(?string $key = null): IdStrategy
    {
        $key ??= $this->ids->default;

        $strategies = $this->ids->strategies;

        if (! isset($strategies[$key])) {
            throw new InvalidArgumentException(
                "Unknown chatom id strategy [{$key}]. Available: ".implode(', ', array_keys($strategies)).'.',
            );
        }

        return app()->make($strategies[$key]);
    }
}
