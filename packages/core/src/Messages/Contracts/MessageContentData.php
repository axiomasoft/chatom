<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Documents\Data\MessageDocument;

/** Optional read-only send/edit pipeline capability for owner validation, including edits removing owned content. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageContentData
{
    public function content(): ?MessageDocument;

    /** null for send; immutable original document for edit. */
    public function storedContent(): ?MessageDocument;

    /** Caller-supplied send receipt key; null for edits. Allows owner stages to reserve their key namespaces. */
    public function clientMessageId(): ?string;

    /** @return array<string, mixed>|null */
    public function extraData(): ?array;
}
