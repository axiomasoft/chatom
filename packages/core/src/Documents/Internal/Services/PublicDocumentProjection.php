<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Support\Internal\Values;
use LogicException;
use Packman\Attributes\Internal;

/** Shared projection only; never writes a projected document back to storage. */
#[Internal]
final readonly class PublicDocumentProjection
{
    public function __construct(private NodeRegistry $nodes) {}

    public function document(MessageDocument $document): MessageDocument
    {
        $changed = false;
        $content = $this->walk($document->content, $changed);

        return $changed ? new MessageDocument($document->schemaVersion, $content) : $document;
    }

    /** @param list<ResolvedExtension> $nodes
     * @return list<ResolvedExtension>
     */
    public function resolved(array $nodes, MessageDocument $canonical): array
    {
        $attrs = [];
        foreach ($canonical->extensionNodes() as $node) {
            $safe = $this->attributes($node);

            if ($safe !== null) {
                $attrs[$safe['instanceId']] = $safe;
            }
        }

        return array_map(static function (ResolvedExtension $node) use ($attrs): ResolvedExtension {
            $safe = $attrs[$node->instanceId] ?? null;

            return $safe === null ? $node : new ResolvedExtension($node->type, $safe['version'], $node->instanceId,
                $safe['fallbackText'], $safe['data'], $node->status, $node->reason);
        }, $nodes);
    }

    /** @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function walk(array $nodes, bool &$changed): array
    {
        foreach ($nodes as $index => $node) {
            $attrs = $node['attrs'] ?? null;
            $safe = ($node['type'] ?? null) === 'extension' && is_array($attrs) ? $this->attributes(Values::record($attrs)) : null;

            if ($safe !== null) {

                if ($safe['ext'] !== ($attrs['ext'] ?? null) || $safe['instanceId'] !== ($attrs['instanceId'] ?? null)) {
                    throw new LogicException('PUBLIC_NODE_IDENTITY_CHANGED');
                }
                $nodes[$index] = ['type' => 'extension', 'attrs' => $safe];
                $changed = true;
            } elseif (is_array($node['content'] ?? null)) {
                $nodes[$index]['content'] = $this->walk(array_map(Values::record(...), array_values($node['content'])), $changed);
            }
        }

        return $nodes;
    }

    private function projector(mixed $slug): ?ProjectsPublicNode
    {
        if (! is_string($slug) || ! $this->nodes->has($slug)) {
            return null;
        }
        $codec = $this->nodes->get($slug)->codec;

        return $codec !== null && is_a($codec, ProjectsPublicNode::class, true) ? new $codec : null;
    }

    /** @param array<string, mixed> $attrs
     * @return array{ext: string, instanceId: string, version: int, fallbackText: string, data: array<string, mixed>}|null
     */
    private function attributes(array $attrs): ?array
    {
        $projector = $this->projector($attrs['ext'] ?? null);

        if ($projector instanceof ProjectsPublicNode) {
            return $projector->publicAttributes($attrs);
        }

        // A persisted opt-in survives plugin disable/removal: an unknown node is preserved in storage, private on egress.
        if (($attrs['disclosure'] ?? null) !== 'owner') {
            return null;
        }

        return ['ext' => is_string($attrs['ext'] ?? null) ? $attrs['ext'] : '',
            'instanceId' => is_string($attrs['instanceId'] ?? null) ? $attrs['instanceId'] : '',
            'version' => is_int($attrs['version'] ?? null) ? $attrs['version'] : 1,
            'fallbackText' => '[Reference]', 'data' => []];
    }
}
