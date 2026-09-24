<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * Additive D19 receipt table for the default panel. down() drops this table
 * only. The live message unique key is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createTable(panel: $this->panel(), entity: 'receipts');
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropTable(panel: $this->panel(), entity: 'receipts');
    }

    private function panel(): Panel
    {
        return (new Panel)->id('default');
    }
};
