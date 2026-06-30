<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Resources\Topics;

use Chatom\Forum\Http\Resources\Taxonomy\ForumTagResource;
use Chatom\Forum\Models\Topics\ForumTopic;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a forum topic. Read-only transformation of an already-loaded
 * ForumTopic — no queries, no authorization here (the controller authorizes). The
 * post list is NOT embedded; it is returned alongside as a separate cursor-
 * paginated collection so the two read paths stay independent.
 *
 * @mixin ForumTopic
 */
final class ForumTopicResource extends JsonResource
{
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'channel_id' => (string) $this->channel_id,
            'slug' => $this->slug,
            'first_message_id' => $this->first_message_id !== null ? (string) $this->first_message_id : null,
            'accepted_message_id' => $this->accepted_message_id !== null ? (string) $this->accepted_message_id : null,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'accepted_by_member_id' => $this->accepted_by_member_id,
            'forum_mode' => $this->forum_mode,
            'sort_mode' => $this->sort_mode,
            'view_count' => (int) $this->view_count,
            'pinned_at' => $this->pinned_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'category_id' => $this->category_id,
            'hot_score' => $this->hot_score,
            'top_score' => $this->top_score,
            'needs_rerank' => (bool) $this->needs_rerank,
            'score_updated_at' => $this->score_updated_at?->toIso8601String(),
            'seo_meta' => $this->seo_meta,
            // Applied facet tags, only when the relation was eager-loaded (the topic
            // list does). Tags are facets — their presence here NEVER implies the
            // topic's visibility depends on them.
            'tags' => ForumTagResource::collection($this->whenLoaded('tags')),
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
