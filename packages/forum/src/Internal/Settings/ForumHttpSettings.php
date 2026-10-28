<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

use Chatom\Http\RouteDependencyProfile;

final readonly class ForumHttpSettings implements RouteDependencyProfile
{
    public function __construct(public string $profile = 'standard-ui') {}

    public function requiresEndpointGroups(): bool
    {
        return $this->profile === 'standard-ui';
    }
}
