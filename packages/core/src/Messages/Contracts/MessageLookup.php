<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Messages\Models\Message;

#[Spi(kind: Spi::CALL, since: '1.0')]
interface MessageLookup
{
    public function find(string $id, ?string $space = null): ?Message;
}
