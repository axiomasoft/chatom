<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Default-space channels table. Delegates to SpaceTablesBuilder so the shipped
 * chatom_* schema and any generated per-space schema share one column source
 * (no drift). The default space carries no prefix/map, so it resolves to the
 * configured chatom.table_names.* and chatom.ids.default at run time.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createTable(space: $this->space(), entity: 'channels');
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropTable(space: $this->space(), entity: 'channels');
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
