<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Nodes;

use Chatom\Documents\Contracts\MessageNodePayload;

final readonly class BadgePayload implements MessageNodePayload
{
    public function __construct(public string $title) {}

    public static function fromArray(array $data): self
    {
        return new self(is_string($data['title'] ?? null) ? $data['title'] : '');
    }

    public function toArray(): array
    {
        return ['title' => $this->title];
    }

    public function rules(): array
    {
        return ['title' => ['present', 'string', 'max:80']];
    }
}
