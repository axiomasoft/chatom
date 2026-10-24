<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Contracts\Messages;

/** Source probe: calling a classified core owner port is no sink of this package; the SQL lives in the owner adapter. */
final class LegalOwnerPortCalls
{
    public function __construct(private readonly MessageTransitions $transitions, private readonly Messages $messages) {}

    public function edit(object $context): void
    {
        $this->transitions->update($context, ['body' => 'x'], 1);
        $this->messages->delete($context);
    }
}
