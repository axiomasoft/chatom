<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumIntegritySchema;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Forward integrity for forum topics, taxonomy, votes and rank keys.
 * Does not edit the published 2026_06_30 migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumIntegritySchema)->apply(panel: $this->panel());
    }

    public function down(): void
    {
        (new ForumIntegritySchema)->revert(panel: $this->panel());
    }

    private function panel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
    }
};
