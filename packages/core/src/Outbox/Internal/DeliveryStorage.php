<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use LogicException;

/** Physical ledger belongs to the storage owner; the row keeps the original alias space. */
final class DeliveryStorage
{
    public static function table(SpaceDefinitions $spaces, SpaceId $space, string $logical = 'outbox_deliveries'): string
    {
        $visited = [];
        $owner = $spaces->get($space);
        $connection = $owner->connectionName();
        while (($alias = $owner->aliasOfId()) !== null) {
            if (isset($visited[$alias])) {
                throw new LogicException('DELIVERY_STORAGE_ALIAS_CYCLE');
            }
            $visited[$alias] = true;
            $owner = $spaces->get(SpaceId::from($alias));
        }

        if ($owner->connectionName() !== $connection) {
            throw new LogicException('DELIVERY_STORAGE_CONNECTION_MISMATCH');
        }

        return $owner->table($logical);
    }
}
