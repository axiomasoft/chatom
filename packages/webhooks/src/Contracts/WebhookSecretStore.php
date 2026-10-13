<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Webhooks\Data\Secret;
use DateTimeImmutable;
use SensitiveParameter;

/** Hosts may replace encrypted columns with a provisioned KMS or vault. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WebhookSecretStore
{
    public function current(string $endpointId): Secret;

    public function previous(string $endpointId, DateTimeImmutable $at): ?Secret;

    public function rotate(string $endpointId, #[SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int;
}
