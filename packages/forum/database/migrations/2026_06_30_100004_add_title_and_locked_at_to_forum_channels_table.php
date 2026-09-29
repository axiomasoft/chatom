<?php

declare(strict_types=1);

use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Adds the two forum-facing columns to the FORUM space's channels table, mirroring
 * core's add_title_and_locked_at_to_chatom_channels migration which adds them to the
 * default-space chatom_channels. The shared SpaceTablesBuilder::defineChannels does
 * NOT carry them (the default space gains them via that separate alter, so folding
 * them into the builder would double-add on the default space) — so each per-space
 * channels table that needs them adds them itself:
 *   - title      the topic's human display heading, set on channel CREATE by
 *                CreateTopicAction (a forum topic always carries a title)
 *   - locked_at  the moderation tombstone for a closed/locked topic, null while open
 *
 * Both nullable/no-default so the table stays valid. Runs AFTER the forum space-tables
 * migration (100000) created forum_channels. The space — and thus the physical table
 * name — is resolved from config('chatom-forum.space') via the registry, never hardcoded.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(SpaceTransactions::class)->schema($this->space()->spaceId())->table($this->table(), function (Blueprint $table): void {
            $table->string('title')->nullable()->after('name');
            $table->timestamp('locked_at')->nullable()->after('archived_at');
        });
    }

    public function down(): void
    {
        app(SpaceTransactions::class)->schema($this->space()->spaceId())->table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['title', 'locked_at']);
        });
    }

    private function table(): string
    {
        return $this->space()->table('channels');
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
