<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Persistence;

use Acme\Threads\Contracts\ThreadSubjects;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;

final readonly class DatabaseThreadSubjects implements ThreadSubjects
{
    private const string TYPE = '/^[a-z][a-z0-9_.:-]{0,63}$/';

    public function __construct(private SpaceDefinitions $spaces, private SpaceTransactions $transactions) {}

    public function bind(SpaceId $space, string $channelId, string $subjectType, string $subjectId): void
    {
        if (preg_match(self::TYPE, $subjectType) !== 1) {
            throw new InvalidArgumentException("Thread subject type [{$subjectType}] must match ".self::TYPE);
        }

        if ($subjectId === '' || strlen($subjectId) > 64) {
            throw new InvalidArgumentException('Thread subject id must be 1..64 bytes.');
        }
        // The connection of the space is the one the caller's transaction runs on.
        $subjects = $this->transactions->connection($space)->table($this->spaces->get($space)->table('acme_thread_subjects'));
        $bound = (clone $subjects)->where('subject_type', $subjectType)->where('subject_id', $subjectId)->value('channel_id');

        if ($bound !== null) {
            if ((string) $bound === $channelId) {
                return;
            }

            throw new InvalidArgumentException("Thread subject [{$subjectType}:{$subjectId}] is bound to another channel.");
        }
        $subjects->insert(['channel_id' => $channelId, 'subject_type' => $subjectType, 'subject_id' => $subjectId]);
    }
}
