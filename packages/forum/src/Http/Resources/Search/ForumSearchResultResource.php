<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Resources\Search;

use Chatom\Forum\Models\Search\ForumSearchDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One forum search hit: the post ref (message + channel), the topic-context facets
 * (category, accepted) and a plain-text snippet of the match. Read-only shaping of an
 * already-loaded ForumSearchDocument — no queries, no authorization (visibility is
 * enforced by the read repository before a row reaches here).
 *
 * @property ForumSearchDocument $resource
 */
final class ForumSearchResultResource extends JsonResource
{
    /**
     * The maximum snippet length — a bounded excerpt of the matched body so the list
     * payload stays small; the client opens the topic for the full post.
     */
    private const SNIPPET_LENGTH = 200;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message_id' => (string) $this->resource->message_id,
            'channel_id' => (string) $this->resource->channel_id,
            'category_id' => $this->resource->category_id !== null
                ? (string) $this->resource->category_id
                : null,
            'author_id' => (string) $this->resource->author_id,
            'is_accepted' => (bool) $this->resource->is_accepted,
            'snippet' => $this->snippet(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }

    /**
     * A bounded plain-text excerpt of the matched body. Whitespace is collapsed and the
     * excerpt is truncated with an ellipsis — a portable snippet (no engine highlight
     * markup, which is a per-driver concern deferred with the FTS tuning pass).
     */
    private function snippet(): string
    {
        $body = trim((string) preg_replace('/\s+/', ' ', $this->resource->body_text));

        if (mb_strlen($body) <= self::SNIPPET_LENGTH) {
            return $body;
        }

        return rtrim(mb_substr($body, 0, self::SNIPPET_LENGTH)).'…';
    }
}
