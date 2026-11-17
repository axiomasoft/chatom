<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Messages\Models\Message;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The persisted result of message.send, available from Persist onward.
 * The fact fixes the model reference; contributed relations may be hydrated on the public model.
 * Companions still write only their own tables. Replay restores the result without running Project
 * or AfterCommit stages. Every operation owns a distinct, write-once fact.
 *
 * @deprecated Host-only compatibility. First-party stages use PersistedMessage in-transaction
 * and CompletedMessage after Project. Removal requires a separately approved versioned release.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SentMessage
{
    public function __construct(public Message $message) {}
}
