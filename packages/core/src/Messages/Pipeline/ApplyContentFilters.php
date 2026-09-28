<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Closure;

/**
 * Pipe 5 — reject a body containing a blocklisted term. Runs BEFORE
 * PersistMessage. The blocklist is a cheap synchronous config list (case-
 * insensitive substring match); a no-op when empty. Heavier automod (ML
 * classifiers, external APIs) is a driver concern, not a config flag (F4).
 */
final class ApplyContentFilters implements MessagePipe
{
    public function handle(SendMessageInput $data, Closure $next): mixed
    {
        /** @var array<int, string> $blocklist */
        $blocklist = config('chatom.content_filters.blocklist', []);

        if ($blocklist === []) {
            return $next($data);
        }

        $haystack = mb_strtolower($data->body);

        foreach ($blocklist as $term) {
            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                throw new MessageRejectedException(reason: 'blocked_content');
            }
        }

        return $next($data);
    }
}
