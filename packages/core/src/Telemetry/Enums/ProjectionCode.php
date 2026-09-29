<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Chatom\Attributes\Spi;

/**
 * Closed projection ids for SIG-PROJ-DRIFT (D25 PRJ-*).
 *
 * @api
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum ProjectionCode: string
{
    case Position = 'PRJ-POSITION';
    case Revision = 'PRJ-REVISION';
    case Unread = 'PRJ-UNREAD';
    case PublicRead = 'PRJ-PUBLIC-READ';
    case Reaction = 'PRJ-REACTION';
    case MemberCount = 'PRJ-MEMBER-COUNT';
    case Activity = 'PRJ-ACTIVITY';
    case ForumVote = 'PRJ-FORUM-VOTE';
    case ForumRank = 'PRJ-FORUM-RANK';
    case ForumSearch = 'PRJ-FORUM-SEARCH';
    case PollTally = 'PRJ-POLL-TALLY';
    case Receipt = 'PRJ-RECEIPT';
    case Attempt = 'PRJ-ATTEMPT';
}
