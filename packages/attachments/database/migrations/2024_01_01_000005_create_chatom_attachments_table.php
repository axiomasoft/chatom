<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Default-space attachments table. Column source is SpaceTablesBuilder (shared
 * with generated per-space schema).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createTable(space: $this->space(), entity: 'attachments');
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropTable(space: $this->space(), entity: 'attachments');
    }

    private function space(): Space
    {
        return app(SpaceDefinitions::class)->default();
    }
};
