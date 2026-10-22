<?php

declare(strict_types=1);

namespace Acme\Demo\Schema;

final class CreateWidgets
{
    public function up(object $schema): void
    {
        $schema->create('widgets', static function (object $table) use ($schema): void {
            $schema->key($table);
            $table->string('name', 64);
            $schema->index($table, ['name'], 'name_idx');
        });
    }
}
