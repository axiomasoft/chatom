<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Repair;

use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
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

/**
 * PRJ-POLL-TALLY: recompute instance data from ballots. Does not persist viewer votes.
 */
#[Internal]
final readonly class PollTallyRebuilder implements ProjectionRebuilder
{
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

        foreach ($ids as $instanceId) {
            $instance = PollExtension::forSpace(resolve(SchemaSpaceResolver::class)->resolve($space->getId()))->newQuery()->find($instanceId);

            if (! $instance instanceof PollExtension) {
                $drifted++;

                continue;
            }

            $expected = $this->aggregate($instance, $space);
            $current = is_array($instance->data) ? $instance->data : [];

            if (! $this->matchesAggregate($current, $expected)) {
                $drifted++;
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
        $query = PollExtension::forSpace(resolve(SchemaSpaceResolver::class)->resolve($space->getId()))->newQuery()->whereKey($id);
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
        $counts = PollVote::forSpace(resolve(SchemaSpaceResolver::class)->resolve($space->getId()))->newQuery()->toBase()
            ->where('poll_instance_id', $instance->getKeyType() === 'int' ? (int) $key : (string) $key)
            ->selectRaw('option_id, COUNT(*) as aggregate')
            ->groupBy('option_id')
            ->pluck('aggregate', 'option_id');

        // Zero-vote choices cannot be recovered from ballots or a damaged tally map.
        // The document owns option identities; old rows without a matching node keep their legacy key set.
        $optionIds = $this->documentOptions($instance, $space)
            ?? array_values(array_unique([
                ...array_keys(is_array($instance->data['tallies'] ?? null) ? $instance->data['tallies'] : []),
                ...$counts->keys()->all(),
            ]));
        $tallies = [];
        $totalVotes = 0;

        foreach ($optionIds as $optionId) {
            $count = (int) $counts->get((string) $optionId, 0);
            $tallies[(string) $optionId] = $count;
            $totalVotes += $count;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /** @return list<string>|null */
    private function documentOptions(PollExtension $instance, Space $space): ?array
    {
        $message = resolve(MessageSnapshotReader::class)->find(SpaceId::from($space->getId()), MessageId::from($instance->message_id));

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
