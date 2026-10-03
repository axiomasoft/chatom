<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Nodes;

use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Exceptions\NodePayloadException;

final class V1ToV2 implements NodeUpgrader
{
    public function from(): int
    {
        return 1;
    }

    public function upgrade(array $data): array
    {
        if (array_keys($data) !== ['label'] || ! is_string($data['label'])) {
            throw new NodePayloadException(reason: 'badge_payload_invalid', path: 'label');
        }

        return ['title' => $data['label']];
    }
}
