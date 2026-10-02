<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

/** Blackboard fact: the ops_touches row of this run (or of the replayed run). */
final readonly class Touched
{
    public function __construct(public string $id) {}
}
