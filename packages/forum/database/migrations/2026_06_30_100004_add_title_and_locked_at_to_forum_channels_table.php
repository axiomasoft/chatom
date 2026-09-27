<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Adds the two forum-facing columns to the FORUM panel's channels table, mirroring
 * core's add_title_and_locked_at_to_chatom_channels migration which adds them to the
 * default-panel chatom_channels. The shared PanelTablesBuilder::defineChannels does
 * NOT carry them (the default panel gains them via that separate alter, so folding
 * them into the builder would double-add on the default panel) — so each per-panel
 * channels table that needs them adds them itself:
 *   - title      the topic's human display heading, set on channel CREATE by
 *                CreateTopicAction (a forum topic always carries a title)
 *   - locked_at  the moderation tombstone for a closed/locked topic, null while open
 *
 * Both nullable/no-default so the table stays valid. Runs AFTER the forum panel-tables
 * migration (100000) created forum_channels. The panel — and thus the physical table
 * name — is resolved from config('chatom-forum.panel') via the registry, never hardcoded.
 */
return new class extends Migration
{
    public function up(): void
    {
        PanelTransaction::schema($this->panel())->table($this->table(), function (Blueprint $table): void {
            $table->string('title')->nullable()->after('name');
            $table->timestamp('locked_at')->nullable()->after('archived_at');
        });
    }

    public function down(): void
    {
        PanelTransaction::schema($this->panel())->table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['title', 'locked_at']);
        });
    }

    private function table(): string
    {
        return $this->panel()->table('channels');
    }

    private function panel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
    }
};
