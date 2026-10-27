<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Notifications\Enums\PushDeliveryMode;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PushSettings
{
    /** @param array<string, string> $destinationRevisions Stable semantic destination revisions; never secrets. */
    public function __construct(public PushDeliveryMode $deliveryMode = PushDeliveryMode::Durable, public array $destinationRevisions = []) {}

    public function revision(string $driver): string
    {
        return $this->destinationRevisions[$driver] ?? '1';
    }
}
