<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Registry;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates the `thread_items` table of the registry fixture component `comments`. */
final class ThreadItemsStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('thread_items', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('label');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('thread_items');
    }
}
