<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Repair;

use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Enums\PollProjection;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use stdClass;

/**
 * PRJ-POLL-TALLY: recompute instance data from ballots. Does not persist viewer votes.
 */
#[Internal]
final readonly class PollTallyRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private SchemaSpaceResolver $spaces,
        private MessageSnapshotReader $messages,
    ) {}

    public function projection(): Projection
    {
        return PollProjection::Tally;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $drifted = 0;

        if ($ids !== []) {
            $schemaSpace = $this->spaces->resolve($space->getId());
            $model = PollExtension::forSpace($schemaSpace);
            $validKeys = [];
            foreach ($ids as $instanceId) {
                if ($model->acceptsChatomKey($instanceId)) {
                    $validKeys[$instanceId] = $model->getKeyType() === 'int' ? (int) $instanceId : $instanceId;
                }
            }

            /** @var array<string, PollExtension> $instances */
            $instances = [];
            foreach (array_chunk(array_values($validKeys), 500) as $chunk) {
                foreach ($model->newQuery()->whereKey($chunk)->get() as $row) {
                    /** @var int|string $rowKey */
                    $rowKey = $row->getKey();
                    $instances[(string) $rowKey] = $row;
                }
            }

            /** @var array<string, array<string, int>> $countsByInstance */
            $countsByInstance = [];
            $voteModel = PollVote::forSpace($schemaSpace);
            $foundKeys = array_map(
                static function (PollExtension $row): int|string {
                    /** @var int|string $key */
                    $key = $row->getKey();

                    return $row->getKeyType() === 'int' ? (int) $key : (string) $key;
                },
                array_values($instances),
            );
            foreach (array_chunk($foundKeys, 500) as $chunk) {
                /** @var Collection<int, object{poll_instance_id: int|string, option_id: string, aggregate: int|numeric-string}&stdClass> $rows */
                $rows = $voteModel->newQuery()->toBase()
                    ->whereIn('poll_instance_id', $chunk)
                    ->selectRaw('poll_instance_id, option_id, COUNT(*) as aggregate')
                    ->groupBy('poll_instance_id', 'option_id')
                    ->get();
                foreach ($rows as $row) {
                    $countsByInstance[(string) $row->poll_instance_id][$row->option_id] = (int) $row->aggregate;
                }
            }

            /** @var array<string, MessageSnapshot> $snapshotsByMessage */
            $snapshotsByMessage = [];
            $spaceId = SpaceId::from($space->getId());
            $uniqueMessageIds = [];
            foreach ($instances as $instance) {
                $uniqueMessageIds[$instance->message_id] = MessageId::from($instance->message_id);
            }
            foreach (array_chunk(array_values($uniqueMessageIds), 500) as $chunk) {
                foreach ($this->messages->findMany($spaceId, $chunk) as $snapshot) {
                    $snapshotsByMessage[$snapshot->id->value] = $snapshot;
                }
            }

            foreach ($ids as $instanceId) {
                $instance = $instances[$instanceId] ?? null;

                if (! $instance instanceof PollExtension) {
                    $drifted++;

                    continue;
                }

                $expected = $this->aggregateFromCounts(
                    $instance,
                    $countsByInstance[$instanceId] ?? [],
                    $this->documentOptionsFromSnapshot($instance, $snapshotsByMessage[$instance->message_id] ?? null),
                );
                $current = is_array($instance->data) ? $instance->data : [];

                if (! $this->matchesAggregate($current, $expected)) {
                    $drifted++;
                }
            }
        }

        return new RepairManifest(
            projection: PollProjection::Tally,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $model = PollExtension::forSpace($this->spaces->resolve($space->getId()));

        if (! $model->acceptsChatomKey($id)) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $query = $model->newQuery()->whereKey($model->getKeyType() === 'int' ? (int) $id : $id);
        $query->getQuery()->lockForUpdate();
        $instance = $query->first();

        if (! $instance instanceof PollExtension) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $aggregate = $this->aggregate($instance, $space);
        $current = is_array($instance->data) ? $instance->data : [];

        if (($current['closed'] ?? false) === true) {
            $aggregate['closed'] = true;
        }

        $instance->forceFill(['data' => $aggregate])->save();
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array{tallies: array<string, int>, totalVotes: int}  $expected
     */
    private function matchesAggregate(array $current, array $expected): bool
    {
        $tallies = $current['tallies'] ?? null;
        $total = $current['totalVotes'] ?? -1;

        if (! is_array($tallies) || count($tallies) !== count($expected['tallies'])
            || ! $this->matchesCount($total, $expected['totalVotes'])) {
            return false;
        }
        foreach ($expected['tallies'] as $option => $count) {
            if (! array_key_exists($option, $tallies)) {
                return false;
            }
            $value = $tallies[$option];

            if (! $this->matchesCount($value, $count, nullable: true)) {
                return false;
            }
        }

        return true;
    }

    private function matchesCount(mixed $value, int $count, bool $nullable = false): bool
    {
        return match (true) {
            is_bool($value) => (int) $value === $count,
            $value === null => $nullable && $count === 0,
            is_numeric($value) => ($value + 0) === $count || ($value + 0) === (float) $count,
            default => false,
        };
    }

    /**
     * @return array{tallies: array<string, int>, totalVotes: int}
     */
    private function aggregate(PollExtension $instance, Space $space): array
    {
        /** @var int|string|null $key Eloquent primary key. */
        $key = $instance->getKey();
        /** @var Collection<string, int|numeric-string> $counts SQL COUNT result. */
        $counts = PollVote::forSpace($this->spaces->resolve($space->getId()))->newQuery()->toBase()
            ->where('poll_instance_id', $instance->getKeyType() === 'int' ? (int) $key : (string) $key)
            ->selectRaw('option_id, COUNT(*) as aggregate')
            ->groupBy('option_id')
            ->pluck('aggregate', 'option_id');

        /** @var array<string, int> $countMap */
        $countMap = [];
        foreach ($counts as $optionId => $count) {
            $countMap[$optionId] = (int) $count;
        }

        $message = $this->messages->find(SpaceId::from($space->getId()), MessageId::from($instance->message_id));

        return $this->aggregateFromCounts($instance, $countMap, $this->documentOptionsFromSnapshot($instance, $message));
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<string>|null  $documentOptions
     * @return array{tallies: array<string, int>, totalVotes: int}
     */
    private function aggregateFromCounts(PollExtension $instance, array $counts, ?array $documentOptions): array
    {
        // Zero-vote choices cannot be recovered from ballots or a damaged tally map.
        // The document owns option identities; rows without a matching node keep their existing key set.
        $optionIds = $documentOptions
            ?? array_values(array_unique([
                ...array_keys(is_array($instance->data['tallies'] ?? null) ? $instance->data['tallies'] : []),
                ...array_keys($counts),
            ]));
        $tallies = [];
        $totalVotes = 0;

        foreach ($optionIds as $optionId) {
            $count = $counts[(string) $optionId] ?? 0;
            $tallies[(string) $optionId] = $count;
            $totalVotes += $count;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /** @return list<string>|null */
    private function documentOptionsFromSnapshot(PollExtension $instance, ?MessageSnapshot $message): ?array
    {
        foreach ($message?->content->extensionNodes() ?? [] as $node) {
            if (($node['ext'] ?? null) !== PollNode::SLUG || ($node['instanceId'] ?? null) !== $instance->instance_id) {
                continue;
            }
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];

            return array_values(PollData::fromArray($data)->optionIds());
        }

        return null;
    }
}
