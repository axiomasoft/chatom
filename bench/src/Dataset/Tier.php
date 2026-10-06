<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

use InvalidArgumentException;

/** Cardinalities of one dataset tier (D26 §9, dossier §4). */
final readonly class Tier
{
    public const array NAMES = ['mini', 'ci', 'ref'];

    /**
     * @param  list<int>  $readerBacklogs  unread backlog of the hot-channel readers R0, R1K, R100K, R1M, RALL
     */
    private function __construct(
        public string $name,
        public int $users,
        public int $channels,
        public int $membershipsPerUser,
        public int $actorMemberships,
        public int $hotMessages,
        public int $otherMessages,
        public int $rosterMembers,
        public int $stormUsers,
        public int $pollOptions,
        public int $pollVotes,
        public int $webhookEndpoints,
        public array $readerBacklogs,
        public int $spaceBChannels,
        public int $spaceBMessages,
        public int $stagingAttachments,
    ) {}

    public static function mini(): self
    {
        return new self('mini', 50, 20, 5, 20, 2000, 1000, 200, 50, 4, 100, 3, [0, 10, 100, 500, 2000], 5, 500, 10);
    }

    public static function ci(): self
    {
        return new self('ci', 2000, 200, 10, 200, 50000, 100000, 2000, 500, 10, 2000, 20, [0, 1000, 5000, 20000, 50000], 50, 20000, 1000);
    }

    public static function ref(): self
    {
        return new self('ref', 20000, 10000, 20, 1000, 5000000, 1000000, 10000, 10000, 10, 20000, 500, [0, 1000, 100000, 1000000, 5000000], 1000, 500000, 10000);
    }

    public static function from(string $name): self
    {
        return match ($name) {
            'mini' => self::mini(),
            'ci' => self::ci(),
            'ref' => self::ref(),
            default => throw new InvalidArgumentException("Unknown bench tier [{$name}]; expected one of: ".implode(', ', self::NAMES)),
        };
    }

    /** Users seated in the hot channel: every storm reactor and every poll voter must be able to act there. */
    public function hotMembers(): int
    {
        return max($this->stormUsers, $this->pollVotes);
    }

    /** Distinct user ids the dataset may reference (the nominal `users` plus roster, storm and voter extras). */
    public function userPool(): int
    {
        return max($this->users, $this->hotMembers(), $this->rosterMembers);
    }

    /** Users seated in every channel of the second space (the noisy-neighbour senders). */
    public function spaceBMembers(): int
    {
        return min(64, $this->userPool());
    }

    /** Messages in the first space: the hot channel plus the uniformly filled rest. */
    public function messages(): int
    {
        return $this->hotMessages + $this->otherMessages;
    }
}
