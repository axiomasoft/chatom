<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Registry;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** The second step of the registry fixture component: an index on `items_t`. */
final class ItemsIndexStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('items_t', static function (Blueprint $table) use ($schema): void {
            $schema->index($table, ['label'], 'label_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('items_t', static function (Blueprint $table) use ($schema): void {
            $table->dropIndex($schema->name('items_t', 'label_idx'));
        });
    }
}
