<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * Default-panel members table. Column source is PanelTablesBuilder (shared with
 * generated per-panel schema). The default panel keeps participants enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createTable(panel: $this->panel(), entity: 'members');
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropTable(panel: $this->panel(), entity: 'members');
    }

    private function panel(): Panel
    {
        return (new Panel)->id('default');
    }
};
