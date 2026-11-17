<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Models\Message;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** @deprecated 1.0 MessageSnapshotReader or ViewerMessageReader. Host-only compatibility; unreleased announcement, no removal scheduled. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageLookup
{
    public function find(string $id, ?string $space = null): ?Message;
}
