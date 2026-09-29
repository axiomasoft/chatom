<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Additive D19 receipt table for the default space. down() drops this table
 * only. The live message unique key is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createTable(space: $this->space(), entity: 'receipts');
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropTable(space: $this->space(), entity: 'receipts');
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
