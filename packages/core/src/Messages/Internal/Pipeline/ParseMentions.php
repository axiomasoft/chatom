<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Closure;

/**
 * Pipe 2 — extract mention targets into $data->mentions (durable targets, so the
 * Mention rows are not re-parsed later). When the canonical document is present
 * (the normal case, after ValidateContent) the targets are read straight from
 * the `mention` nodes — no regex, no ambiguity. If no document is available
 * (a bare plain-string send that skipped ValidateContent) it falls back to a
 * simple regex over the body. Caller-supplied mentions are always merged.
 */
final class ParseMentions implements MessagePipe
{
    /**
     * Matches @handle / @user_id tokens: a letter/underscore start then word
     * characters, dots or hyphens (handles and slug-ish ids).
     */
    private const string MENTION_PATTERN = '/(?<![\\w@])@([a-zA-Z0-9_][\\w.\\-]*)/';

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        $parsed = $data->content instanceof MessageDocument
            ? $data->content->mentionUserIds()
            : $this->fromBody(body: $data->body);

        /** @var array<int, string|int> $mentions */
        $mentions = array_values(array_unique([...$data->mentions, ...$parsed]));

        return $next($data->with(mentions: $mentions));
    }

    /**
     * @return array<int, string>
     */
    private function fromBody(string $body): array
    {
        preg_match_all(self::MENTION_PATTERN, $body, $matches);

        return $matches[1];
    }
}
