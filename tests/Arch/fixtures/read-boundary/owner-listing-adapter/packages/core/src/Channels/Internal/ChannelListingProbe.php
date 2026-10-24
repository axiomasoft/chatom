<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal;

use Illuminate\Database\Query\Builder;

/** Source probe: an owner-issued listing seam adds an owner predicate to a caller-owned builder; it starts no query. Never executed. */
final class ChannelListingProbe
{
    public function constrain(Builder $query): Builder
    {
        return $query->where('chatom_channels.archived_at', null);
    }
}
