<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates `stray`, a table that no component lists in tables(). */
final class CreateUndeclaredTableStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('stray', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
        });
    }

    public function down(SpaceSchema $schema): void {}
}
