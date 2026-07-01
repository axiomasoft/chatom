<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * Intentionally empty (forum-4 slice). The topic feed ranking schema — hot_score /
 * top_score as NON-NULL default 0 and the feed order indexes
 * (chatom_forum_topics_hot_idx / _top_idx / _needs_rerank_idx) — is defined directly
 * in ForumTables::defineTopics, the SINGLE source of the chatom_forum_topics shape, so
 * a fresh install gets sort-safe, indexed score columns from the topics migration
 * itself. This placeholder is kept so the migration sequence stays stable; adding the
 * columns/indexes here as well would collide with the table's own definition.
 *
 * DEFERRED (noted, not built): forum_topic_daily_stats for daily-period top (7/30/365d
 * rollups) — top_score is the all-time cumulative quality for now.
 */
return new class extends Migration
{
    public function up(): void
    {
        // No-op: ranking columns/indexes live in ForumTables::defineTopics.
    }
};
