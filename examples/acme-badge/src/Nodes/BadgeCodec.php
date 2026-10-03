<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Nodes;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Exceptions\NodePayloadException;

final class BadgeCodec implements NodeCodec
{
    public function decode(array $data): BadgePayload
    {
        if (array_keys($data) !== ['title'] || ! is_string($data['title']) || mb_strlen($data['title']) > 80) {
            throw new NodePayloadException(reason: 'badge_payload_invalid', path: 'title');
        }

        return BadgePayload::fromArray($data);
    }

    public function encode(MessageNodePayload $payload): array
    {
        if (! $payload instanceof BadgePayload) {
            throw new NodePayloadException(reason: 'badge_payload_invalid');
        }

        return $payload->toArray();
    }
}
