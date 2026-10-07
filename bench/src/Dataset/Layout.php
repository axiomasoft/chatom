<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

/**
 * The arithmetic shape of a dataset: which ids exist, how many messages each channel holds and which channels each
 * user sits in. Everything is a pure function of the tier and the seed, so the generator, the profiles and the tests
 * agree on ids without reading the database.
 */
final class Layout
{
    public const int DEFAULT_SEED = 20261006;

    /** @var list<int> first global message ordinal of every channel of the first space */
    private array $offsets = [];

    /** @var list<int> */
    private array $counts = [];

    /** @var list<int> */
    private array $offsetsB = [];

    /** @var list<int> */
    private array $countsB = [];

    public function __construct(public readonly Tier $tier, public readonly int $seed = self::DEFAULT_SEED)
    {
        [$this->offsets, $this->counts] = $this->spread($tier->channels, $tier->hotMessages, $tier->otherMessages);
        [$this->offsetsB, $this->countsB] = $this->spread($tier->spaceBChannels, 0, $tier->spaceBMessages, hot: false);
    }

    public function userId(int $n): string
    {
        return DeterministicId::uuid7($this->seed, 'user', $n);
    }

    public function actorId(): string
    {
        return $this->userId(Names::ACTOR);
    }

    public function readerId(int $reader): string
    {
        return $this->userId(Names::READER_FIRST_USER + $reader);
    }

    public function channelId(int $channel): string
    {
        return DeterministicId::uuid7($this->seed, 'channel', $channel);
    }

    public function channelIdB(int $channel): string
    {
        return DeterministicId::uuid7($this->seed, 'channel_b', $channel);
    }

    public function messageCount(int $channel): int
    {
        return $this->counts[$channel];
    }

    public function messageCountB(int $channel): int
    {
        return $this->countsB[$channel];
    }

    /** Global ordinal of the message at `$position` (1-based) of a first-space channel. */
    public function messageOrdinal(int $channel, int $position): int
    {
        return $this->offsets[$channel] + $position - 1;
    }

    public function messageOrdinalB(int $channel, int $position): int
    {
        return $this->offsetsB[$channel] + $position - 1;
    }

    public function messageId(int $channel, int $position): string
    {
        return DeterministicId::uuid7($this->seed, 'message', $this->messageOrdinal($channel, $position));
    }

    public function messageIdB(int $channel, int $position): string
    {
        return DeterministicId::uuid7($this->seed, 'message_b', $this->messageOrdinalB($channel, $position));
    }

    public function stormPosition(): int
    {
        return max(1, intdiv($this->tier->hotMessages, Names::STORM_POSITION_DIVISOR));
    }

    public function pollPosition(): int
    {
        return max(1, intdiv($this->tier->hotMessages, Names::POLL_POSITION_DIVISOR));
    }

    public function stormMessageId(): string
    {
        return $this->messageId(Names::HOT_CHANNEL, $this->stormPosition());
    }

    public function pollMessageId(): string
    {
        return $this->messageId(Names::HOT_CHANNEL, $this->pollPosition());
    }

    /** Creation time of the message with the given global ordinal; history ends one second before the seed "now". */
    public function createdAt(int $ordinal, int $total): string
    {
        return gmdate('Y-m-d H:i:s', Names::SEED_NOW_UNIX - ($total - $ordinal));
    }

    /**
     * Channels (indexes) a user is seated in. The acting user holds `actorMemberships` seats, the other nominal users
     * `membershipsPerUser` consecutive channels, the first `hotMembers` users the hot channel and the first
     * `rosterMembers` the roster channel.
     *
     * @return list<int>
     */
    public function memberChannels(int $user): array
    {
        $tier = $this->tier;
        $seats = [];

        if ($user === Names::ACTOR) {
            for ($i = 0; $i < min($tier->actorMemberships, $tier->channels); $i++) {
                $seats[$i] = true;
            }
        } elseif ($user < $tier->users) {
            for ($k = 0; $k < $tier->membershipsPerUser; $k++) {
                $seats[($user * $tier->membershipsPerUser + $k) % $tier->channels] = true;
            }
        }

        if ($user < $tier->hotMembers()) {
            $seats[Names::HOT_CHANNEL] = true;
        }

        if ($user < $tier->rosterMembers) {
            $seats[Names::ROSTER_CHANNEL] = true;
        }

        $channels = array_keys($seats);
        sort($channels);

        return $channels;
    }

    /** A user seated in the given first-space channel: user `c div k` holds seat `c mod k` of its `k` consecutive channels. */
    public function memberOf(int $channel): int
    {
        return intdiv($channel, $this->tier->membershipsPerUser);
    }

    /**
     * Active roster size of every first-space channel, index → seats.
     *
     * @return array<int, int>
     */
    public function memberCounts(): array
    {
        $counts = array_fill(0, $this->tier->channels, 0);

        for ($user = 0; $user < $this->tier->userPool(); $user++) {
            foreach ($this->memberChannels($user) as $channel) {
                $counts[$channel]++;
            }
        }

        return $counts;
    }

    /** Read-state watermark of a seat: readers of the hot channel trail by their backlog, every other seat is caught up. */
    public function lastReadPosition(int $user, int $channel): int
    {
        $reader = $user - Names::READER_FIRST_USER;

        if ($channel === Names::HOT_CHANNEL && $reader >= 0 && $reader < count(Names::READERS)) {
            return max(0, $this->counts[$channel] - $this->tier->readerBacklogs[$reader]);
        }

        return $this->counts[$channel];
    }

    /** @return array{list<int>, list<int>} offsets and counts per channel */
    private function spread(int $channels, int $hotMessages, int $otherMessages, bool $hot = true): array
    {
        $rest = $hot ? $channels - 1 : $channels;
        $base = intdiv($otherMessages, max(1, $rest));
        $extra = $otherMessages % max(1, $rest);
        $offsets = [];
        $counts = [];
        $offset = 0;

        for ($i = 0; $i < $channels; $i++) {
            $slot = $hot ? $i - 1 : $i;
            $count = $hot && $i === 0 ? $hotMessages : $base + ($slot < $extra ? 1 : 0);
            $offsets[] = $offset;
            $counts[] = $count;
            $offset += $count;
        }

        return [$offsets, $counts];
    }
}
