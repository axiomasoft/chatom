<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

/** Single hot-path operations `bench:probe` times one call at a time on the seeded dataset. */
enum ProbeOperation: string
{
    /** Text message into a rotating non-hot channel by one of its members. */
    case Send = 'send';
    /** First history page of the hot channel. */
    case History = 'history';
    /** History page from a cursor in the middle of the hot channel. */
    case HistoryDeep = 'history_deep';
    /** First page of the acting user's channel list. */
    case Channels = 'channels';
    /** Total unread count of the acting user. */
    case TotalUnread = 'total_unread';
    /** Mark the hot channel read by the acting user. */
    case Read = 'read';
    /** Add a new member to the roster channel. */
    case Join = 'join';
    /** Create a channel seating 50 members. */
    case Create = 'create';

    public function defaultIterations(): int
    {
        return $this === self::Create ? 10 : 60;
    }
}
