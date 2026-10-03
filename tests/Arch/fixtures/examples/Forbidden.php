<?php

declare(strict_types=1);

namespace Acme\Forbidden;

use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Testkit\PackageTestCase;

// Negative control: one internal core type and one unclassified test helper.
final class Forbidden
{
    public function inspect(NodeRegistry $registry, PackageTestCase $test): void {}
}
