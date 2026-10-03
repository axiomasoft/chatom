<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use PHPUnit\Framework\Assert;
use SensitiveParameter;

final readonly class CanaryScanner
{
    public function __construct(#[SensitiveParameter] private string $canary) {}

    public function assertNoCanary(string $haystack): void
    {
        Assert::assertStringNotContainsString($this->canary, $haystack, 'Signing secret escaped its boundary.');
    }
}
