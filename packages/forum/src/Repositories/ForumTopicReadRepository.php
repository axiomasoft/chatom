<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories;

use Chatom\Forum\Models\ForumTopic;

/**
 * Read side of the forum topic store: slug/key lookups for the HTTP read path.
 * Opens no transactions and performs no mutations. The post list is NOT read here
 * — it flows through core's MessageService::history (the channel message history),
 * so the forum never duplicates the cursor-pagination read.
 */
final readonly class ForumTopicReadRepository
{
    /**
     * The topic for a public slug, or null when absent. The canonical read key
     * for GET /forum/topics/{slug}.
     */
    public function findBySlug(string $slug): ?ForumTopic
    {
        return ForumTopic::query()->withSlug($slug)->first();
    }

    /**
     * Whether a slug is already taken — used by the slug-derivation step to keep
     * the unique constraint satisfied before insert.
     */
    public function slugExists(string $slug): bool
    {
        return ForumTopic::query()->withSlug($slug)->exists();
    }
}
