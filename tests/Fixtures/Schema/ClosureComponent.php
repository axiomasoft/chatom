<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Closure;

/** Holds an executable value, so it can never be part of process-owned definitions. */
final class ClosureComponent implements SchemaComponent
{
    public function __construct(private ?Closure $hook = null) {}

    public function id(): string
    {
        return 'closure';
    }

    public function tables(): array
    {
        return ['closure_t'];
    }

    public function steps(): array
    {
        return ['2026_10_01_000950_create_closure' => FixtureStep::class];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $this->hook === null || ($this->hook)($space);
    }
}
