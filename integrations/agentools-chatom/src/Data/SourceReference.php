<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Nodes\Shape;
use Chatom\Documents\Exceptions\NodePayloadException;

final readonly class SourceReference
{
    private function __construct(public string $owner, public string $id, public ?string $channel = null) {}

    /**
     * @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $owner = $data['owner'] ?? null;

        if (! in_array($owner, ['chatom', 'knowledge', 'files', 'artifacts', 'actions'], true)) {
            throw new NodePayloadException('invalid_owner');
        }
        Shape::keys($data, $owner === 'chatom' ? ['owner', 'id', 'channel_id'] : ['owner', 'id']);

        return new self($owner, Shape::id($data['id']), $owner === 'chatom' ? Shape::id($data['channel_id']) : null);
    }

    /**
     * @return array<string, string> */
    public function toArray(): array
    {
        return ['owner' => $this->owner, 'id' => $this->id, ...($this->channel === null ? [] : ['channel_id' => $this->channel])];
    }

    public function channelId(): string
    {
        return $this->channel ?? throw new NodePayloadException('invalid_source_channel');
    }

    public function key(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }
}
