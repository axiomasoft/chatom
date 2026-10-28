<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Operations;

/** Write-once fact. No model, lazy collection, request or mutable nested state. */
final readonly class BadgeAwardedFact
{
    public function __construct(
        public string $awardId,
        public string $messageId,
        public string $instanceId,
        public string $title,
        public string $spaceId,
        public string $occurredAt,
        public int $revision = 1,
    ) {}

    /** @return array<string, int|string> Shared allowlist, independent of viewer hydration. */
    public function eventData(): array
    {
        return [
            'award_id' => $this->awardId, 'message_id' => $this->messageId,
            'instance_id' => $this->instanceId, 'title' => $this->title,
            'space_id' => $this->spaceId, 'occurred_at' => $this->occurredAt, 'revision' => $this->revision,
        ];
    }

    public static function identity(string $space, string $message, string $instance): string
    {
        return hash('sha256', json_encode([$space, $message, $instance], JSON_THROW_ON_ERROR));
    }
}
