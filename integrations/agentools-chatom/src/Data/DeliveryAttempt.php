<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

/** In-process only; not client metadata and never persisted by the adapter. */
final readonly class DeliveryAttempt
{
    public const string KEY = 'agentools.delivery';

    public function __construct(public DeliveryIntent $intent, public string $fence) {}
}
