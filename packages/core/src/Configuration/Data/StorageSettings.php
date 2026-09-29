<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Illuminate\Database\Eloquent\Model;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class StorageSettings
{
    /**
     * @param  array<string, string>  $tables
     * @param  array<string, class-string<Model>>  $models
     */
    public function __construct(
        public array $tables,
        public array $models,
    ) {}

    public function table(string $key): string
    {
        return $this->tables[$key] ?? throw FrozenDefinitionException::forMessage("Compiled storage has no table for [{$key}].");
    }

    /** @return class-string<Model> */
    public function model(string $entity): string
    {
        return $this->models[$entity] ?? throw FrozenDefinitionException::forMessage("Compiled storage has no model for [{$entity}].");
    }
}
