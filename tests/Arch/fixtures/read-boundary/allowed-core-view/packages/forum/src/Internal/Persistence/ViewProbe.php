<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Data\MessageView;
use Illuminate\Support\Collection;

/** Source probe: an immutable core view type and a page of views cross the seam, never a model. Never executed. */
final class ViewProbe
{
    /** @return Collection<int, MessageView> */
    public function views(MessageView $anchor): Collection
    {
        return new Collection([$anchor]);
    }
}
