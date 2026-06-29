<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * Default-panel channels table. Delegates to PanelTablesBuilder so the shipped
 * chatom_* schema and any generated per-panel schema share one column source
 * (no drift). The default panel carries no prefix/map, so it resolves to the
 * configured chatom.table_names.* and chatom.ids.default at run time.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createTable(panel: $this->panel(), entity: 'channels');
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropTable(panel: $this->panel(), entity: 'channels');
    }

    private function panel(): Panel
    {
        return (new Panel)->id('default');
    }
};
