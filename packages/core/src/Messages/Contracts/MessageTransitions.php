<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Operations\Data\MessageTransition;
use Chatom\Operations\Data\MessageTransitionOutcome;

#[Spi(kind: SpiKind::Call, since: '1.0')]
/** @deprecated Host-only model compatibility. First-party code uses MessageTransitionsV2. */
interface MessageTransitions
{
    public function lock(string $channelId, string $messageId, ?string $space = null): MessageTransition;

    /** @param  array<string, mixed>  $attributes */
    public function update(MessageTransition $context, array $attributes, int $expectedRevision): MessageTransitionOutcome;
}
