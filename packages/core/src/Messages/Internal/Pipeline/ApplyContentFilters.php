<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\ContentFilterSettings;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Closure;

/**
 * Pipe 5 — reject a body containing a blocklisted term. Runs BEFORE
 * PersistMessage. The blocklist is a cheap synchronous config list (case-
 * insensitive substring match); a no-op when empty. Heavier automod (ML
 * classifiers, external APIs) is a driver concern, not a config flag (F4).
 */
final readonly class ApplyContentFilters implements MessagePipe
{
    public function __construct(private ContentFilterSettings $filters) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        /** @var array<int, string> $blocklist */
        $blocklist = $this->filters->blocklist;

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
