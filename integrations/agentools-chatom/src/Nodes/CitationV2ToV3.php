<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use Chatom\Documents\Contracts\NodeUpgrader;

/** Preserve unpinned current-object semantics; an upgrader cannot invent an original source revision. */
final class CitationV2ToV3 implements NodeUpgrader
{
    public function from(): int
    {
        return 2;
    }

    public function upgrade(array $data): array
    {
        return (new CitationCodec)->decode($data)->toArray();
    }
}
