<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Panels\PanelRegistry;
use Closure;

/**
 * Pipe 1 — trim and normalise the body, then enforce the configured maximum
 * length. Runs BEFORE PersistMessage: it may reject the send (empty body with no
 * attachments, body over the limit). Returns an enriched DTO copy carrying the
 * normalised body. The length ceiling is a per-panel setting (panel ?? global).
 */
final class NormalizeContent implements MessagePipe
{
    public function __construct(
        private readonly PanelRegistry $panels,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $body = trim(preg_replace('/[ \t]+/', ' ', $data->body) ?? '');

        if ($body === '' && $data->attachments === []) {
            throw new MessageRejectedException(reason: 'empty_message');
        }

        $panel = $this->panels->get($data->panel ?? 'default');

        $max = (int) $panel->settingValue('messages.max_length', 4000);

        if ($max > 0 && mb_strlen($body) > $max) {
            throw new MessageRejectedException(reason: 'message_too_long');
        }

        return $next($data->with(body: $body));
    }
}
