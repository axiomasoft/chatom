<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use AgenTools\Chatom\Data\ResponseIdentity;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\ProjectsPublicNode;

final class ResponseCodec implements NodeCodec, ProjectsPublicNode
{
    public const string FALLBACK = '[AI response]';

    public function decode(array $data): MessageNodePayload
    {
        return TranscriptPayload::fromArray(ResponseIdentity::fromArray($data)->toArray());
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $this->decode($payload->toArray())->toArray();
    }

    public function publicAttributes(array $attrs): array
    {
        // Response state is disclosed only by the owner-authorized viewer projection, like the refs.
        return Shape::publicAtom($attrs, self::FALLBACK);
    }
}
