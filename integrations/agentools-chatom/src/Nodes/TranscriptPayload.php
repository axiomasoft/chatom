<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use Chatom\Documents\Contracts\MessageNodePayload;

final readonly class TranscriptPayload implements MessageNodePayload
{
    /**
     * @param array<string, mixed> $data */
    private function __construct(private array $data) {}

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function rules(): array
    {
        return []; // Codecs validate the entire closed shape before this DTO is constructed.
    }
}
