<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Exceptions\NodePayloadException;

final class ReferenceV1ToV2 implements NodeUpgrader
{
    public function from(): int
    {
        return 1;
    }

    public function upgrade(array $data): array
    {
        Shape::keys($data, ['ref']);

        if (! is_array($data['ref'])) {
            throw new NodePayloadException('invalid_source');
        }

        return ['source' => SourceReference::fromArray(Shape::record($data['ref']))->toArray()];
    }
}
