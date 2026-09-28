<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\PanelRegistry;
use Closure;

/**
 * Pipe 1 — enforce the configured maximum length on the derived plaintext body.
 * Runs AFTER ValidateContent (which established the canonical document and the
 * server-derived `body`) and BEFORE PersistMessage, so it may still reject an
 * over-long send. The empty-message guard now lives in ValidateContent; this pipe
 * is the per-panel length ceiling (panel ?? global) measured on the plaintext.
 */
final readonly class NormalizeContent implements MessagePipe
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $panel = $this->panels->get($data->panel ?? 'default');

        $max = (int) $panel->settingValue('messages.max_length', 4000);

        if ($max > 0 && mb_strlen($data->body) > $max) {
            throw new MessageRejectedException(reason: 'message_too_long');
        }

        return $next($data);
    }
}
