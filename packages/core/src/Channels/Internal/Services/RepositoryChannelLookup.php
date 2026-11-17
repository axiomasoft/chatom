<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Services;

use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RepositoryChannelLookup implements ChannelLookup
{
    public function __construct(private ChannelRepository $channels) {}

    public function find(string $id, ?string $space = null): ?Channel
    {
        return $this->channels->find(id: $id, space: $space);
    }
}
