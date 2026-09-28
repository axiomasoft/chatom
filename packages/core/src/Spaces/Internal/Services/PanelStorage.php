<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

/**
 * Compiled physical storage identity for one panel (D06). Connection plus the
 * conversation tables is one boundary; an alias must match this exactly.
 */
final readonly class PanelStorage
{
    public function __construct(
        public string $connection,
        public string $channels,
        public string $members,
        public string $messages,
    ) {}

    public function fingerprint(): string
    {
        return implode("\0", [
            $this->connection,
            $this->channels,
            $this->members,
            $this->messages,
        ]);
    }
}
