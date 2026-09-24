<?php

declare(strict_types=1);

namespace Chatom\Events;

/**
 * One P06 family, one wire key, one schema. Schema version is not an entity revision.
 */
final readonly class EventFamily
{
    public function __construct(
        public string $family,
        public string $wireKey,
        public EventKind $kind,
        public EventAudience $audience,
        public bool $webhook,
        public string $schema,
        public string $revisionScope,
        public string $recovery,
        public int $schemaVersion = 1,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'family' => $this->family,
            'wire_key' => $this->wireKey,
            'kind' => $this->kind->value,
            'audience' => $this->audience->value,
            'webhook' => $this->webhook,
            'schema' => $this->schema,
            'schema_version' => $this->schemaVersion,
            'revision_scope' => $this->revisionScope,
            'recovery' => $this->recovery,
        ];
    }
}
