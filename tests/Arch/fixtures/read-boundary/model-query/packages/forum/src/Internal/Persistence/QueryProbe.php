<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

/** Source probe: queries started on foreign models. Never executed. */
final class QueryProbe
{
    public function viaStatic(): mixed
    {
        return Message::query()->where('id', 1)->first();
    }

    public function viaInstance(): mixed
    {
        return (new Channel)->newQuery()->get();
    }
}
