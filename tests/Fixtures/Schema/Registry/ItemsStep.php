<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Registry;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates the `items_t` table of a registry fixture component. */
final class ItemsStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('items_t', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('label');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('items_t');
    }
}
