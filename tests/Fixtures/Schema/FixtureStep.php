<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates the `fixture` table of {@see FixtureComponent}. */
final class FixtureStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('fixture', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('label');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('fixture');
    }
}
