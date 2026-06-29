<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\MessagePipe;
use Chatom\Data\SendMessageData;
use Chatom\Exceptions\MessageRejectedException;
use Closure;

/**
 * Pipe 1 — trim and normalise the body, then enforce the configured maximum
 * length. Runs BEFORE PersistMessage: it may reject the send (empty body with no
 * attachments, body over the limit). Returns an enriched DTO copy carrying the
 * normalised body.
 */
final class NormalizeContent implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $body = trim(preg_replace('/[ \t]+/', ' ', $data->body) ?? '');

        if ($body === '' && $data->attachments === []) {
            throw new MessageRejectedException(reason: 'empty_message');
        }

        $max = (int) config('chatom.messages.max_length', 4000);

        if ($max > 0 && mb_strlen($body) > $max) {
            throw new MessageRejectedException(reason: 'message_too_long');
        }

        return $next($data->with(body: $body));
    }
}
