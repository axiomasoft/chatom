<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

final readonly class TouchCommand
{
    public function __construct(
        public string $label,
        public ?string $clientKey = null,
        public bool $failAfterWrite = false,
    ) {}
}
