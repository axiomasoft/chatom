<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Messages\Data\MessageId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** @deprecated Host-only reply port; use DurableAgentReply for replay-safe semantic outcomes. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface AgentReply
{
    public function send(string $body): MessageId;

    public function draft(string $body): MessageId;

    public function revise(MessageId $message, string $body): void;

    /** Alias of revise for existing handlers. */
    public function edit(MessageId $message, string $body): void;
}
