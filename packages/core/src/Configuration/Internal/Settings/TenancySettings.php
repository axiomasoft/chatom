<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Spaces\Contracts\TenantContext;

final readonly class TenancySettings
{
    /** @param  class-string<TenantContext>  $context */
    public function __construct(
        public string $context,
    ) {}
}
