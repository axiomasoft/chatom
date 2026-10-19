<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Registry;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates the `eu_items` table of the registry fixture component `eu_comments`. */
final class EuItemsStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('eu_items', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('label');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('eu_items');
    }
}
