<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Compatibility\LegacyHostNodeStateAdapter;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

/** Deprecated external-host lifecycle. Owner stores are dispatched only by OperationNodeStates. */
#[Internal]
final readonly class ExtensionChildWriter
{
    public const string MORPH_ALIAS = LegacyHostNodeStateAdapter::MORPH_ALIAS;

    public function __construct(private NodeRegistry $nodes) {}

    /** @return list<string> */
    public function persist(MessageDocument $document, string $messageId, string $space): array
    {
        $kept = [];
        foreach ($document->extensionNodes() as $attrs) {
            $slug = $attrs['ext'] ?? null;

            if (! is_string($slug) || ! $this->nodes->has($slug)) {
                continue;
            }
            $definition = $this->nodes->get($slug);

            if ($definition->stateModel === null || ! is_string($attrs['instanceId'] ?? null)) {
                continue;
            }
            resolve(LegacyHostNodeStateAdapter::class)->persist($definition, SpaceId::from($space), $messageId, $attrs);
            $kept[$attrs['instanceId']] = $attrs['instanceId'];
        }

        return array_values($kept);
    }

    public function reconcile(MessageDocument $document, string $messageId, string $space): void
    {
        $this->persist($document, $messageId, $space);
        $groups = [];
        foreach ($this->nodes->all() as $definition) {
            if ($definition->stateModel !== null) {
                $groups[$definition->stateModel] ??= ['definition' => $definition, 'retained' => []];
            }
        }
        foreach ($document->extensionNodes() as $attrs) {
            $slug = $attrs['ext'] ?? null;
            $definition = is_string($slug) && $this->nodes->has($slug) ? $this->nodes->get($slug) : null;

            if ($definition?->stateModel !== null && is_string($attrs['instanceId'] ?? null)) {
                $groups[$definition->stateModel] ??= ['definition' => $definition, 'retained' => []];
                $groups[$definition->stateModel]['retained'][] = $attrs['instanceId'];
            }
        }
        foreach ($groups as $group) {
            resolve(LegacyHostNodeStateAdapter::class)->reconcile($group['definition'], SpaceId::from($space), $messageId, $group['retained']);
        }
    }
}
