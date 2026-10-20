<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** The forum-like `topics` table that a third component must not reference without declaring the forum. */
final class CreateTopicsStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('topics', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('title');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('topics');
    }
}
