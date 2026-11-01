<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Exceptions\NodePayloadException;

abstract class ReferenceCodec implements NodeCodec, ProjectsPublicNode
{
    protected const array OWNERS = [];

    public const string FALLBACK = '[Reference]';

    public function decode(array $data): MessageNodePayload
    {
        Shape::keys($data, ['source']);

        if (! is_array($data['source'])) {
            throw new NodePayloadException('invalid_source');
        }
        $source = SourceReference::fromArray(Shape::record($data['source']));

        if (! in_array($source->owner, static::OWNERS, true)) {
            throw new NodePayloadException('invalid_owner');
        }

        return TranscriptPayload::fromArray(['source' => $source->toArray()]);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $this->decode($payload->toArray())->toArray();
    }

    public function publicAttributes(array $attrs): array
    {
        // Channel broadcasts and push have no source-owner grant; even a previously valid ref is private here.
        return Shape::publicAtom($attrs, static::FALLBACK, true);
    }
}
