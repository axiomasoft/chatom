<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Illuminate\Contracts\Container\Container;

final readonly class ContainerStageResolver implements StageResolver
{
    public function __construct(private Container $container) {}

    public function make(string $class): object
    {
        return $this->container->make($class);
    }
}
