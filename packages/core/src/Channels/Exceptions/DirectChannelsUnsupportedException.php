<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * A direct (1:1) channel was requested on a panel whose id strategy is not in the
 * uuid family (D15). Deterministic DM ids are a UUIDv5 over the sorted participant
 * pair, so they require a uuid key column: a bigint key would truncate the hash to
 * a collision (id=0) and a ulid key would reject the format. direct() is therefore
 * a uuid-only feature; switch the panel to the uuid7 strategy to enable it.
 */
final class DirectChannelsUnsupportedException extends ChatomException
{
    public static function forPanel(string $panel, string $strategy): self
    {
        return new self(
            'direct()/deterministic DM ids require a uuid id strategy on panel '
            ."[{$panel}]; got [{$strategy}]. Switch the panel to the uuid7 strategy "
            .'to use direct channels.',
        );
    }
}
