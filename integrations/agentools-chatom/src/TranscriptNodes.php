<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\CitationCodec;
use AgenTools\Chatom\Nodes\ResponseCodec;
use Chatom\Documents\Exceptions\NodePayloadException;

/** Canonical node constructors, not a send/delivery API. */
final class TranscriptNodes
{
    /** @return array<string, mixed> */
    public static function citation(SourceReference $source, int $revision, string $instance): array
    {
        $data = (new CitationCodec)->decode(['source' => $source->toArray(), 'source_revision' => $revision])->toArray();

        return self::node('agentools.ai-citation', $instance, 3, CitationCodec::FALLBACK, $data);
    }

    /**
     * @return array<string, mixed> */
    public static function reference(string $slug, SourceReference $source, string $instance): array
    {
        $codec = TranscriptPlugin::CODECS[$slug] ?? null;

        if ($codec === null || $codec === ResponseCodec::class) {
            throw new NodePayloadException('invalid_reference_kind');
        }
        $data = (new $codec)->decode(['source' => $source->toArray()])->toArray();

        return self::node($slug, $instance, $slug === 'agentools.ai-citation' ? 3 : 2, $codec::FALLBACK, $data);
    }

    /**
     * @return array<string, mixed> */
    public static function response(ResponseIdentity $identity, string $instance = 'response'): array
    {
        return self::node('agentools.response', $instance, 1, ResponseCodec::FALLBACK, $identity->toArray());
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed> */
    private static function node(string $slug, string $instance, int $version, string $fallback, array $data): array
    {
        return ['type' => 'extension', 'attrs' => ['ext' => $slug, 'instanceId' => $instance, 'version' => $version,
            'fallbackText' => $fallback, 'data' => $data, 'disclosure' => 'owner']];
    }
}
