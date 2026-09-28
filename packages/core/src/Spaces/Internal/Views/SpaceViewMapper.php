<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Views;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Spaces\Space;

final class SpaceViewMapper
{
    public function map(Space $space): SpaceView
    {
        $featureNames = [
            'members',
            'reads',
            'extra_data',
            'threads',
            'mixed_members',
            ...array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
        ];

        return new SpaceView(
            id: SpaceId::from($space->getId()),
            features: array_values(array_filter($featureNames, $space->featureEnabled(...))),
            channelTypes: array_values($space->allowedChannelTypes() ?? [$space->channelTypeKey()]),
        );
    }
}
