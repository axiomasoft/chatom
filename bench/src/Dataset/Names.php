<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

/**
 * Named dataset entities. Channel and user entities are indexes into the generator layout (ids come from
 * {@see Layout}); positions inside the hot channel are fractions of its length so every tier keeps the same shape.
 */
final class Names
{
    /** User index of the acting identity (`X-Bench-Actor`); seated in the first `actorMemberships` channels. */
    public const int ACTOR = 0;

    public const int HOT_CHANNEL = 0;

    public const int ROSTER_CHANNEL = 1;

    /** First user index of the hot-channel readers; reader `k` is user `READER_FIRST_USER + k`. */
    public const int READER_FIRST_USER = 1;

    /** @var list<string> readers of the hot channel, in backlog order */
    public const array READERS = ['R0', 'R1K', 'R100K', 'R1M', 'RALL'];

    public const string SPACE_A = 'default';

    public const string SPACE_B = 'bench_b';

    public const string SPACE_B_PREFIX = 'chatom_benchb';

    public const string POLL_INSTANCE = 'bench-poll';

    /** Hot-channel positions are `max(1, messages / divisor)`. */
    public const int STORM_POSITION_DIVISOR = 10;

    public const int POLL_POSITION_DIVISOR = 5;

    /** @var list<string> */
    public const array EMOJIS = ['👍', '❤️', '😂', '🎉', '😮', '😢', '🔥', '👀', '🙏', '💯'];

    /** Seed-time "now": messages end just before it, staging attachments are older than two hours at any later run. */
    public const string SEED_NOW = '2026-01-01 00:00:00';

    public const int SEED_NOW_UNIX = 1767225600;
}
