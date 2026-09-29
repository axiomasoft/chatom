<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class MigrationSettings
{
    public function __construct(
        public ?string $path,
    ) {}

}
