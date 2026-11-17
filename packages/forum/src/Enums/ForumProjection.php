<?php

declare(strict_types=1);

namespace Chatom\Forum\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Chatom\Repair\Contracts\Projection;

/** The derived values the forum can verify and rebuild with chatom:repair. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ForumProjection: string implements Projection
{
    /** Per-post vote totals. */
    case Vote = 'PRJ-FORUM-VOTE';

    /** Topic rank scores. */
    case Rank = 'PRJ-FORUM-RANK';

    /** Search documents of posts. */
    case Search = 'PRJ-FORUM-SEARCH';
}
