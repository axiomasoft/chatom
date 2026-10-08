<?php

declare(strict_types=1);

namespace Acme\Forbidden;

use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Tests\Arch\Support\ExampleBoundary;

// Negative control: one internal core type and one unclassified Chatom type.
final class Forbidden
{
    public function inspect(NodeRegistry $registry, ExampleBoundary $unclassified): void {}
}
