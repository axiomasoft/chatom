<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Exceptions\NodePayloadException;

final class CitationCodec extends ReferenceCodec
{
    protected const array OWNERS = ['chatom', 'knowledge'];

    public const string FALLBACK = '[Citation]';

    public function decode(array $data): MessageNodePayload
    {
        if (! array_key_exists('source_revision', $data)) {
            return parent::decode($data);
        }
        Shape::keys($data, ['source', 'source_revision']);
        $payload = parent::decode(['source' => $data['source']])->toArray();
        $source = Shape::record($payload['source']);

        if (! in_array($source['owner'] ?? null, ['chatom', 'knowledge'], true)
            || ! is_int($data['source_revision']) || $data['source_revision'] < 1) {
            throw new NodePayloadException('invalid_source_revision');
        }

        return TranscriptPayload::fromArray([...$payload, 'source_revision' => $data['source_revision']]);
    }

    public function publicAttributes(array $attrs): array
    {
        $safe = Shape::publicAtom($attrs, self::FALLBACK);

        if (in_array($safe['version'], [1, 2], true)) {
            $safe['version'] = 3;
        }

        return $safe;
    }
}
