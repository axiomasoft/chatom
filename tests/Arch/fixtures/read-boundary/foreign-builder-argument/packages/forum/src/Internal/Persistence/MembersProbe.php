<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Members\Models\ChannelMember;
use Illuminate\Database\Eloquent\Builder;

/** Source probe: a foreign model hidden in a generic builder, behind a native union. Never executed. */
final class MembersProbe
{
    /** @param  Builder<ChannelMember>|array<string, mixed>|null  $scope */
    public function narrow(Builder|array|null $scope): void {}
}
