<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

/**
 * A component made of constructor-promoted data only, so it is codec-safe for the definitions cache.
 * Every argument has a default: the container can build it with the compiled sections alone.
 */
final class FixtureComponent implements SchemaComponent
{
    /**
     * @param  list<string>  $tables
     * @param  array<string, class-string>  $steps
     * @param  list<string>  $dependsOn
     * @param  string|null  $onlySpace  restrict the component to one space id
     */
    public function __construct(
        private string $id = 'fixture',
        private array $tables = ['fixture'],
        private array $steps = ['2026_10_01_000900_create_fixture' => FixtureStep::class],
        private array $dependsOn = [],
        private ?string $onlySpace = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function tables(): array
    {
        return $this->tables;
    }

    public function steps(): array
    {
        return $this->steps;
    }

    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $this->onlySpace === null || $this->onlySpace === $space->id;
    }
}
