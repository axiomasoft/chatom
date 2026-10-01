<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates `rich`: an index, a unique index, a foreign key to `fixture` and a CHECK, so doctor has every object class to compare. */
final class RichStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('rich', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'fixture_id');
            $table->string('kind', 16);
            $table->string('code', 32);
            $schema->index($table, ['kind'], 'kind_idx');
            $schema->index($table, ['fixture_id'], 'fixture_idx');
            $schema->unique($table, ['code'], 'code_uq');
            $schema->foreign($table, 'fixture_id', 'fixture', 'fixture_fk');
            $schema->checkIn($table, 'kind', ['a', 'b']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('rich');
    }
}
