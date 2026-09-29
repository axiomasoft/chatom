<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Settings;

use Illuminate\Database\Eloquent\Model;

final readonly class AttachmentStorage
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
        return $this->tables[$key];
    }

    /** @return class-string<Model> */
    public function model(string $key): string
    {
        return $this->models[$key];
    }
}
