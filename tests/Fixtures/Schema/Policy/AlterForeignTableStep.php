<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Adds a column to `messages`, which belongs to another component: an extension the schema policy forbids. */
final class AlterForeignTableStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('messages', static function (Blueprint $table): void {
            $table->string('x')->nullable();
        });
    }

    public function down(SpaceSchema $schema): void {}
}
