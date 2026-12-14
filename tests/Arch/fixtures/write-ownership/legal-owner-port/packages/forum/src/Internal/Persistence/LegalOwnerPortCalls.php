<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Contracts\Messages;

/** Source probe: calling a classified core owner port is no sink of this package; the SQL lives in the owner adapter. */
final class LegalOwnerPortCalls
{
    public function __construct(private readonly MessageTransitionsV2 $transitions, private readonly Messages $messages) {}

    public function edit(mixed $context, mixed $channel, mixed $message): void
    {
        $this->transitions->lock($context, $channel, $message);
        $this->messages->delete($context);
    }
}
