<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\SpaceSchema;
use Closure;

/** The only way to build a SpaceSchema (its constructor is private: steps receive one, they never make one). */
final class SpaceSchemaFactory
{
    /**
     * @param  list<string>  $owned  logical tables of the running component
     * @param  list<string>  $referenceable  owned + tables of the component's dependencies
     */
    public static function make(SchemaSpace $space, string $component, array $owned, array $referenceable, SchemaWriter $writer): SpaceSchema
    {
        return Closure::bind(
            static fn (): SpaceSchema => new SpaceSchema($space, $component, $owned, $referenceable, $writer),
            null,
            SpaceSchema::class,
        )();
    }
}
