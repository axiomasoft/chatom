<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class RouteSettings
{
    /**
     * @param  list<string>  $middleware
     */
    public function __construct(
        public string $prefix,
        public array $middleware,
    ) {}

}
