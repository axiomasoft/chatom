<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Default-space members table. Column source is SpaceTablesBuilder (shared with
 * generated per-space schema). The default space keeps members enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createTable(space: $this->space(), entity: 'members');
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropTable(space: $this->space(), entity: 'members');
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
