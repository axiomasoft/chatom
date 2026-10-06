<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

use Chatom\Bench\Dataset\Writers\BulkWriter;
use Chatom\Bench\Guard\DisposableDatabase;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Generator as Rows;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Writes one deterministic dataset straight into the tables of the first space (and the second one, when it exists)
 * with the invariants `chatom:doctor` checks: positions 1..N without gaps, `next_message_position` = N,
 * `last_message_*` = the last message, `member_count` = active roster, `reaction_summary` = grouped reactions.
 * The only nondeterministic column is the webhook signing-secret ciphertext (random IV); it is not part of the manifest.
 * Webhook endpoints are seeded inactive: with them armed every send fans out into one delivery per endpoint, which
 * would drown every other profile. Only D-WEBHOOK-FANOUT arms them (and disarms them again).
 */
final class Generator
{
    private const int HOUR = 3600;

    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var array<string, array<string, list<string>>> */
    private array $firstIds = [];

    private readonly Layout $layout;

    public function __construct(
        private readonly Tier $tier,
        private readonly SpaceDefinitions $spaces,
        private readonly SpaceTransactions $transactions,
        private readonly StringEncrypter $encrypter,
        private readonly int $seed = Layout::DEFAULT_SEED,
        private readonly string $sinkUrl = 'http://sink:8080',
        private readonly BulkWriter $writer = new BulkWriter,
    ) {
        $this->layout = new Layout($tier, $seed);
    }

    public function run(): SeedManifest
    {
        $started = hrtime(true);
        $previous = Carbon::getTestNow();
        Carbon::setTestNow(Names::SEED_NOW);

        try {
            $this->counts = [];
            $this->firstIds = [];
            $a = $this->spaces->get(SpaceId::from(Names::SPACE_A));
            $b = $this->spaces->has(SpaceId::from(Names::SPACE_B)) ? $this->spaces->get(SpaceId::from(Names::SPACE_B)) : null;
            $dbA = $this->prepare($a);
            $dbB = $b instanceof Space ? $this->prepare($b) : null;

            $this->channels($a, $dbA);
            $this->members($a, $dbA);
            $this->messages($a, $dbA);
            $this->reactions($a, $dbA);
            $this->poll($a, $dbA);
            $this->webhooks($a, $dbA);
            $this->attachments($a, $dbA);

            if ($b instanceof Space && $dbB instanceof Connection) {
                $this->spaceB($b, $dbB);
            }

            $this->analyze([[$a, $dbA], [$b, $dbB]]);
        } finally {
            Carbon::setTestNow($previous);
        }

        $digests = [];

        foreach ($this->firstIds as $space => $tables) {
            foreach ($tables as $table => $ids) {
                $digests[$space][$table] = SeedManifest::digestOf($ids);
            }
        }

        return new SeedManifest($this->tier->name, $this->seed, $this->counts, $digests, (hrtime(true) - $started) / 1e9);
    }

    public function layout(): Layout
    {
        return $this->layout;
    }

    private function prepare(Space $space): Connection
    {
        if ($space->idStrategyKey() !== 'uuid7') {
            throw new LogicException('bench datasets require uuid7');
        }

        $connection = $this->transactions->connection($space->spaceId());
        DisposableDatabase::assertSafe($connection->getConfig() ?? []);

        return $connection;
    }

    private function channels(Space $space, Connection $db): void
    {
        $this->write($space, $db, 'channels', [
            'id', 'type', 'name', 'created_by_type', 'created_by_id', 'frozen', 'revision', 'next_message_position',
            'last_message_id', 'last_message_at', 'member_count', 'created_at', 'updated_at',
        ], $this->channelRows($space, spaceB: false));
    }

    private function members(Space $space, Connection $db): void
    {
        $this->write($space, $db, 'members', self::MEMBER_COLUMNS, $this->memberRows());
    }

    private function messages(Space $space, Connection $db): void
    {
        $this->write($space, $db, 'messages', self::MESSAGE_COLUMNS, $this->messageRows(spaceB: false));
    }

    private function spaceB(Space $space, Connection $db): void
    {
        $this->write($space, $db, 'channels', [
            'id', 'type', 'name', 'created_by_type', 'created_by_id', 'frozen', 'revision', 'next_message_position',
            'last_message_id', 'last_message_at', 'member_count', 'created_at', 'updated_at',
        ], $this->channelRows($space, spaceB: true));
        $this->write($space, $db, 'members', self::MEMBER_COLUMNS, $this->memberRowsB());
        $this->write($space, $db, 'messages', self::MESSAGE_COLUMNS, $this->messageRows(spaceB: true));
    }

    private function reactions(Space $space, Connection $db): void
    {
        $this->write($space, $db, 'reactions', ['id', 'message_id', 'user_type', 'user_id', 'emoji', 'created_at'], $this->reactionRows());
    }

    private function poll(Space $space, Connection $db): void
    {
        $instance = DeterministicId::uuid7($this->seed, 'poll_instance', 0);
        $options = $this->tier->pollOptions;
        $votes = $this->tier->pollVotes;
        $tallies = [];

        for ($k = 0; $k < $options; $k++) {
            $tallies['o'.$k] = intdiv($votes, $options) + ($k < $votes % $options ? 1 : 0);
        }

        $at = $this->at(-self::HOUR);
        $this->write($space, $db, 'poll_extensions', ['id', 'message_id', 'instance_id', 'version', 'data', 'created_at', 'updated_at'], (function () use ($instance, $tallies, $votes, $at): Rows {
            yield [
                'id' => $instance,
                'message_id' => $this->layout->pollMessageId(),
                'instance_id' => Names::POLL_INSTANCE,
                'version' => 1,
                'data' => json_encode(['tallies' => $tallies, 'totalVotes' => $votes], JSON_THROW_ON_ERROR),
                'created_at' => $at,
                'updated_at' => $at,
            ];
        })());
        $this->write($space, $db, 'poll_votes', ['id', 'poll_instance_id', 'user_type', 'user_id', 'option_id', 'created_at'], (function () use ($instance, $votes, $options, $at): Rows {
            for ($user = 0; $user < $votes; $user++) {
                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'poll_vote', $user),
                    'poll_instance_id' => $instance,
                    'user_type' => 'user',
                    'user_id' => $this->layout->userId($user),
                    'option_id' => 'o'.($user % $options),
                    'created_at' => $at,
                ];
            }
        })());
    }

    private function webhooks(Space $space, Connection $db): void
    {
        $at = $this->at(-self::HOUR);
        $this->write($space, $db, 'webhook_endpoints', [
            'id', 'url', 'events', 'signing_secret', 'secret_version', 'is_active', 'revision', 'space', 'delivery_scope',
            'allow_cross_scope', 'failure_count', 'created_at', 'updated_at',
        ], (function () use ($at): Rows {
            for ($n = 0; $n < $this->tier->webhookEndpoints; $n++) {
                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'webhook', $n),
                    'url' => rtrim($this->sinkUrl, '/').'/hook/'.$n,
                    'events' => json_encode(['message.created'], JSON_THROW_ON_ERROR),
                    'signing_secret' => $this->encrypter->encryptString('bench-secret-'.$n),
                    'secret_version' => 1,
                    'is_active' => false,
                    'revision' => 1,
                    'space' => Names::SPACE_A,
                    'delivery_scope' => 'storage',
                    'allow_cross_scope' => false,
                    'failure_count' => 0,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
            }
        })());
    }

    private function attachments(Space $space, Connection $db): void
    {
        $at = $this->at(-3 * self::HOUR);
        $this->write($space, $db, 'attachments', [
            'id', 'type', 'url', 'size_bytes', 'name', 'state', 'storage_key', 'created_at', 'updated_at',
        ], (function () use ($at): Rows {
            for ($n = 0; $n < $this->tier->stagingAttachments; $n++) {
                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'attachment', $n),
                    'type' => 'document',
                    'url' => 'bench://staging/'.$n,
                    'size_bytes' => 1024,
                    'name' => 'staging-'.$n,
                    'state' => 'staging',
                    'storage_key' => 'staging/'.$n,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
            }
        })());
    }

    /** @return Rows<int, array<string, scalar|null>> */
    private function channelRows(Space $space, bool $spaceB): Rows
    {
        $type = $space->channelTypeKey();
        $channels = $spaceB ? $this->tier->spaceBChannels : $this->tier->channels;
        $seats = $spaceB ? array_fill(0, $channels, $this->tier->spaceBMembers()) : $this->layout->memberCounts();
        $total = $spaceB ? $this->tier->spaceBMessages : $this->tier->messages();
        $created = $this->at(-86400);
        $actor = $this->layout->actorId();

        for ($i = 0; $i < $channels; $i++) {
            $count = $spaceB ? $this->layout->messageCountB($i) : $this->layout->messageCount($i);
            $last = $count > 0
                ? ($spaceB ? $this->layout->messageOrdinalB($i, $count) : $this->layout->messageOrdinal($i, $count))
                : null;

            yield [
                'id' => $spaceB ? $this->layout->channelIdB($i) : $this->layout->channelId($i),
                'type' => $type,
                'name' => ($spaceB ? 'bench-b-' : 'bench-').$i,
                'created_by_type' => 'user',
                'created_by_id' => $actor,
                'frozen' => false,
                'revision' => 1,
                'next_message_position' => $count,
                'last_message_id' => $last === null ? null : DeterministicId::uuid7($this->seed, $spaceB ? 'message_b' : 'message', $last),
                'last_message_at' => $last === null ? null : $this->layout->createdAt($last, $total),
                'member_count' => $seats[$i],
                'created_at' => $created,
                'updated_at' => $created,
            ];
        }
    }

    /** @return Rows<int, array<string, scalar|null>> */
    private function memberRows(): Rows
    {
        $joined = $this->at(-86400);
        $n = 0;
        for ($user = 0; $user < $this->tier->userPool(); $user++) {
            $userId = $this->layout->userId($user);

            foreach ($this->layout->memberChannels($user) as $channel) {
                $read = $this->layout->lastReadPosition($user, $channel);

                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'member', $n++),
                    'channel_id' => $this->layout->channelId($channel),
                    'user_type' => 'user',
                    'user_id' => $userId,
                    'channel_role' => $user === Names::ACTOR ? 'owner' : 'member',
                    'revision' => 1,
                    'joined_at' => $joined,
                    'last_read_message_id' => $read >= 1 ? $this->layout->messageId($channel, $read) : null,
                    'last_read_at' => Names::SEED_NOW,
                    'last_read_position' => $read,
                    'unread_count' => 0,
                    'notifications' => true,
                    'created_at' => $joined,
                    'updated_at' => $joined,
                ];
            }
        }
    }

    /** @return Rows<int, array<string, scalar|null>> */
    private function memberRowsB(): Rows
    {
        $joined = $this->at(-86400);
        $n = 0;

        for ($user = 0; $user < $this->tier->spaceBMembers(); $user++) {
            $userId = $this->layout->userId($user);

            for ($channel = 0; $channel < $this->tier->spaceBChannels; $channel++) {
                $read = $this->layout->messageCountB($channel);

                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'member_b', $n++),
                    'channel_id' => $this->layout->channelIdB($channel),
                    'user_type' => 'user',
                    'user_id' => $userId,
                    'channel_role' => $user === Names::ACTOR ? 'owner' : 'member',
                    'revision' => 1,
                    'joined_at' => $joined,
                    'last_read_message_id' => $read >= 1 ? $this->layout->messageIdB($channel, $read) : null,
                    'last_read_at' => Names::SEED_NOW,
                    'last_read_position' => $read,
                    'unread_count' => 0,
                    'notifications' => true,
                    'created_at' => $joined,
                    'updated_at' => $joined,
                ];
            }
        }
    }

    /** @return Rows<int, array<string, scalar|null>> */
    private function messageRows(bool $spaceB): Rows
    {
        $channels = $spaceB ? $this->tier->spaceBChannels : $this->tier->channels;
        $total = $spaceB ? $this->tier->spaceBMessages : $this->tier->messages();
        $kind = $spaceB ? 'message_b' : 'message';
        $pool = $this->tier->userPool();
        $senders = [];

        for ($u = 0; $u < $pool; $u++) {
            $senders[] = $this->layout->userId($u);
        }

        $summary = json_encode(array_fill_keys(Names::EMOJIS, $this->tier->stormUsers), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $poll = $this->pollContent();

        for ($channel = 0; $channel < $channels; $channel++) {
            $count = $spaceB ? $this->layout->messageCountB($channel) : $this->layout->messageCount($channel);
            $channelId = $spaceB ? $this->layout->channelIdB($channel) : $this->layout->channelId($channel);

            for ($position = 1; $position <= $count; $position++) {
                $ordinal = $spaceB ? $this->layout->messageOrdinalB($channel, $position) : $this->layout->messageOrdinal($channel, $position);
                $hot = ! $spaceB && $channel === Names::HOT_CHANNEL;
                $isPoll = $hot && $position === $this->layout->pollPosition();
                $at = $this->layout->createdAt($ordinal, $total);

                yield [
                    'id' => DeterministicId::uuid7($this->seed, $kind, $ordinal),
                    'channel_id' => $channelId,
                    'position' => $position,
                    'position_source' => 'commit',
                    'revision' => 1,
                    'sender_type' => 'user',
                    'sender_id' => $senders[$ordinal % $pool],
                    'type' => 'regular',
                    'content' => $isPoll
                        ? $poll
                        : '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"bench '.$ordinal.'"}]}]}',
                    'body' => $isPoll ? '' : 'bench '.$ordinal,
                    'status' => 'sent',
                    'silent' => false,
                    'reply_count' => 0,
                    'reaction_summary' => $hot && $position === $this->layout->stormPosition() ? $summary : null,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
            }
        }
    }

    /** @return Rows<int, array<string, scalar|null>> */
    private function reactionRows(): Rows
    {
        $message = $this->layout->stormMessageId();
        $at = $this->at(-self::HOUR);
        $n = 0;

        for ($user = 0; $user < $this->tier->stormUsers; $user++) {
            $userId = $this->layout->userId($user);

            foreach (Names::EMOJIS as $emoji) {
                yield [
                    'id' => DeterministicId::uuid7($this->seed, 'reaction', $n++),
                    'message_id' => $message,
                    'user_type' => 'user',
                    'user_id' => $userId,
                    'emoji' => $emoji,
                    'created_at' => $at,
                ];
            }
        }
    }

    private function pollContent(): string
    {
        $options = [];

        for ($k = 0; $k < $this->tier->pollOptions; $k++) {
            $options[] = ['id' => 'o'.$k, 'label' => 'Option '.$k];
        }

        return json_encode([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.poll',
                    'instanceId' => Names::POLL_INSTANCE,
                    'version' => 1,
                    'fallbackText' => '[poll] bench',
                    'data' => ['question' => 'Bench poll', 'options' => $options, 'allowMultiselect' => false],
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>  $columns
     * @param  Rows<int, array<string, scalar|null>>  $rows
     */
    private function write(Space $space, Connection $db, string $entity, array $columns, Rows $rows): void
    {
        $spaceId = $space->getId();
        $table = $space->table($entity);

        if (! $db->getSchemaBuilder()->hasTable($table)) {
            throw new LogicException("Table [{$table}] is missing: the bench stand needs the poll, webhooks and attachments companions.");
        }

        $sample = [];
        $tap = static function () use ($rows, &$sample): Rows {
            foreach ($rows as $row) {
                if (count($sample) < SeedManifest::SAMPLE) {
                    $sample[] = (string) $row['id'];
                }

                yield $row;
            }
        };

        $this->counts[$spaceId][$entity] = $this->writer->write($db, $table, $columns, $tap());
        $this->firstIds[$spaceId][$entity] = $sample;
    }

    /** @param list<array{0: Space|null, 1: Connection|null}> $targets */
    private function analyze(array $targets): void
    {
        foreach ($targets as [$space, $db]) {
            if (! $space instanceof Space || ! $db instanceof Connection || $db->getDriverName() !== 'pgsql') {
                continue;
            }

            foreach (array_keys($this->counts[$space->getId()] ?? []) as $entity) {
                $db->statement('ANALYZE '.$space->table($entity));
            }
        }
    }

    private function at(int $offsetSeconds): string
    {
        return gmdate('Y-m-d H:i:s', Names::SEED_NOW_UNIX + $offsetSeconds);
    }

    private const array MEMBER_COLUMNS = [
        'id', 'channel_id', 'user_type', 'user_id', 'channel_role', 'revision', 'joined_at', 'last_read_message_id',
        'last_read_at', 'last_read_position', 'unread_count', 'notifications', 'created_at', 'updated_at',
    ];

    private const array MESSAGE_COLUMNS = [
        'id', 'channel_id', 'position', 'position_source', 'revision', 'sender_type', 'sender_id', 'type', 'content',
        'body', 'status', 'silent', 'reply_count', 'reaction_summary', 'created_at', 'updated_at',
    ];
}
