<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Topics;

use Chatom\Forum\Models\Topics\ForumTopic;

/**
 * Write side of the forum topic store. Persists the topic row and applies partial
 * updates (e.g. stamping first_message_id after the first post is sent). Opens no
 * transactions and dispatches no events — it runs inside the Action's transaction
 * and the Action owns the lifecycle.
 */
final readonly class ForumTopicStoreRepository
{
    /**
     * Persist a new topic row from a plain attribute map.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): ForumTopic
    {
        $topic = new ForumTopic;
        $topic->fill($attributes);
        $topic->save();

        return $topic;
    }

    /**
     * Apply a partial update to an existing topic row.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(ForumTopic $topic, array $attributes): ForumTopic
    {
        $topic->fill($attributes);
        $topic->save();

        return $topic;
    }
}
