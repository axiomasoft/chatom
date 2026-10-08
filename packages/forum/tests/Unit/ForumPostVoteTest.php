<?php

declare(strict_types=1);

use Chatom\Forum\Votes\Internal\Http\Resources\ForumPostVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;

it('defaults absent stats to zero and preserves stored zero and null values', function (): void {
    expect(ForumPostVote::extra('missing', []))->toBe([
        'vote' => ['score' => 0, 'up_count' => 0, 'down_count' => 0],
    ]);
    $stat = new ForumMessageVoteStat;
    $stat->setRawAttributes(['score' => 0, 'up_count' => 2, 'down_count' => 2]);
    expect(ForumPostVote::extra('present', ['present' => $stat]))->toBe([
        'vote' => ['score' => 0, 'up_count' => 2, 'down_count' => 2],
    ]);
    $stat->setRawAttributes(['score' => null, 'up_count' => null, 'down_count' => null]);
    expect(ForumPostVote::extra('partial', ['partial' => $stat]))->toBe([
        'vote' => ['score' => null, 'up_count' => null, 'down_count' => null],
    ]);
});
