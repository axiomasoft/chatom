<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class ExtraDataSettings
{
    public function __construct(
        public bool $enabled,
    ) {}

}
