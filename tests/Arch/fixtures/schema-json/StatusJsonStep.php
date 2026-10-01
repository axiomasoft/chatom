<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\SchemaJson;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Negative fixture: a JSON column that holds a filtered value (`status`) — SchemaJsonColumnsTest must flag exactly it. */
final class StatusJsonStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('status_table', static function (Blueprint $table): void {
            $table->string('id', 26);
            $table->json('status');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('status_table');
    }
}
