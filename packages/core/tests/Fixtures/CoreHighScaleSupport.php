<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Fixtures;

use Chatom\Actors\Contracts\Actor;
use Closure;
use Illuminate\Support\Facades\DB;

final readonly class CoreTestActor implements Actor
{
    public function __construct(
        private string|int $id,
        private string $name = 'Test Actor',
    ) {}

    public function getChatomId(): string|int
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class CoreQueryCapture
{
    /** @param list<array{sql: string}> $queries */
    private function __construct(public readonly array $queries) {}

    public static function capture(Closure $work): self
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $wasLogging = $connection->logging();
        $connection->enableQueryLog();

        try {
            $work();
        } finally {
            $log = $connection->getQueryLog();

            if (! $wasLogging) {
                $connection->disableQueryLog();
            }
        }

        $queries = array_map(
            static fn (array $entry): array => ['sql' => (string) ($entry['query'] ?? '')],
            $log,
        );

        return new self(array_values($queries));
    }

    public function count(): int
    {
        return count($this->queries);
    }

    public function sqlBlob(): string
    {
        return implode("\n", array_column($this->queries, 'sql'));
    }
}
