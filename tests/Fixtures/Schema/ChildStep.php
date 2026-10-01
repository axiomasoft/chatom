<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates the `notes` table of the dependent fixture component. */
final class ChildStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('notes', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('body');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('notes');
    }
}
