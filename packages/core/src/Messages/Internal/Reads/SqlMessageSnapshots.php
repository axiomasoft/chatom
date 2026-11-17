<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlMessageSnapshots implements MessageSnapshotReader
{
    public function __construct(private ReadStorage $storage) {}

    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
    {
        return $this->findMany($space, [$id])[0] ?? null;
    }

    public function findMany(SpaceId $space, array $ids): array
    {
        ReadInputs::bounded($ids, MessageId::class);
        $ids = array_values(array_unique(array_map(static fn (MessageId $id): string => $id->value, $ids)));

        if ($ids === []) {
            return [];
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();
        $bound = array_map(static fn (string $id): string|int => KeyShape::bind($strategy, $id), $ids);
        $rows = $this->storage->query($space, 'messages')->whereNull('deleted_at')->whereIn('id', $bound)->get();
        $found = [];
        foreach ($rows as $row) {
            $found[Values::string($row->id)] = SnapshotMapper::message(Values::record((array) $row));
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $ordered[] = $found[$id];
            }
        }

        return $ordered;
    }
}
