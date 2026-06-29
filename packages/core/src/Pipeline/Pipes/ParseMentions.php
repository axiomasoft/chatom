<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Closure;

/**
 * Pipe 2 — extract @-mentions from the body into $data->mentions (durable
 * targets, so the Mention rows are not re-parsed from the body later). Mentions
 * already supplied by the caller are preserved and merged. A simple regex over
 * id/handle tokens is enough at this layer.
 */
final class ParseMentions implements MessagePipe
{
    /**
     * Matches @handle / @user_id tokens: a letter/underscore start then word
     * characters, dots or hyphens (handles and slug-ish ids).
     */
    private const MENTION_PATTERN = '/(?<![\\w@])@([a-zA-Z0-9_][\\w.\\-]*)/';

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        preg_match_all(self::MENTION_PATTERN, $data->body, $matches);

        $parsed = $matches[1];

        /** @var array<int, string|int> $mentions */
        $mentions = array_values(array_unique([...$data->mentions, ...$parsed]));

        return $next($data->with(mentions: $mentions));
    }
}
