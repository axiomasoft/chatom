<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Spaces\Internal\SpaceRegistry;
use Closure;

/**
 * Pipe 1 — enforce the configured maximum length on the derived plaintext body.
 * Runs AFTER ValidateContent (which established the canonical document and the
 * server-derived `body`) and BEFORE PersistMessage, so it may still reject an
 * over-long send. The empty-message guard now lives in ValidateContent; this pipe
 * is the per-space length ceiling (space ?? global) measured on the plaintext.
 */
final readonly class NormalizeContent implements MessagePipe
{
    public function __construct(
        private MessageLimits $limits,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        $space = $this->spaces->get($data->space ?? 'default');

        $max = (int) ($space->settingValue('messages.max_length') ?? $this->limits->maxLength);

        if (! $this->limits->unbounded && mb_strlen($data->body) > $max) {
            throw new MessageRejectedException(reason: 'message_too_long');
        }

        return $next($data);
    }
}
