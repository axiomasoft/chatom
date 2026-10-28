<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class ParentValue
{
    /**
     * @param  list<ChildValue>  $children
     */
    public function __construct(
        public ChildValue $child,
        public array $children,
    ) {}
}
