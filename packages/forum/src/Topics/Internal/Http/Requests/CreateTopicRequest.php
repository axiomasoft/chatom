<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Requests;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Http\Requests\ChatomFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the open-a-topic payload before it reaches ForumTopicController. The
 * author is resolved from the request attribute (the chatom.actor provider), not
 * the body — the body carries only the topic title, its first post content and the
 * forum mode. The slug is DERIVED from the title server-side, never accepted from
 * the client.
 *
 * The first post content mirrors a message send: a structured `content` document
 * OR a plain `body` string; at least one must be present so the topic is never
 * opened empty.
 */
final class CreateTopicRequest extends ChatomFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required_without:body', 'nullable', 'array'],
            'body' => ['required_without:content', 'nullable', 'string'],
            'forum_mode' => ['sometimes', 'nullable', 'string', Rule::in($this->allowedModes())],
            'category' => ['sometimes', 'nullable', 'string'],
            'tags' => ['sometimes', 'array'],
            'tags.*' => ['string'],
        ];
    }

    /**
     * The placement category slug, or null when the topic is opened at the root. The
     * category is the SECURITY/visibility boundary; existence and the category↔tag
     * rules are enforced by the create-topic operation, not here.
     */
    public function categorySlug(): ?string
    {
        $category = $this->validated('category');

        return is_string($category) && $category !== '' ? $category : null;
    }

    /**
     * The requested tag slugs to apply. Existence, the restricted-tag grant and the
     * category rules are enforced by the create-topic operation. Tags never change visibility.
     *
     * @return array<int, string>
     */
    public function tagSlugs(): array
    {
        $tags = $this->validated('tags');

        if (! is_array($tags)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $tag): string => is_string($tag) ? $tag : '', $tags),
            static fn (string $tag): bool => $tag !== '',
        ));
    }

    public function title(): string
    {
        return StoredValue::string($this->validated('title'));
    }

    public function body(): string
    {
        $body = $this->validated('body');

        return is_string($body) ? $body : '';
    }

    /**
     * The canonical first-post document hydrated from the structured `content`
     * payload, or null when the caller sent only a plain `body`.
     */
    public function contentDocument(): ?MessageDocument
    {
        $content = $this->validated('content');

        if (! is_array($content) || $content === []) {
            return null;
        }

        /** @var array<string, mixed> $content */
        return MessageDocument::fromArray($content);
    }

    /**
     * The client's idempotency key (the X-Idempotency-Key header), or null when absent: a retry with the same key
     * replays the topic the first call opened instead of opening a second one.
     */
    public function idempotencyKey(): ?string
    {
        $key = $this->header('X-Idempotency-Key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    public function forumMode(): string
    {
        $mode = $this->validated('forum_mode');

        return is_string($mode) && $mode !== '' ? $mode : $this->defaultMode();
    }

    /**
     * @return array<int, string>
     */
    private function allowedModes(): array
    {
        /** @var array<int, string> $modes */
        $modes = resolve(ForumSettings::class)->forumModes;

        return $modes;
    }

    private function defaultMode(): string
    {
        return resolve(ForumSettings::class)->forumMode;
    }
}
