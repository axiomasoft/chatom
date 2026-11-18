<?php

declare(strict_types=1);

namespace Acme\Threads\Contracts;

use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Names the host object a channel is the discussion of. The owner of the channel calls it from its own Persist stage, in
 * the transaction of its operation; only the threads package writes the subjects table.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ThreadSubjects
{
    /**
     * Binding the same channel to the same subject again is a no-op.
     *
     * @param  string  $subjectType  an opaque `^[a-z][a-z0-9_.:-]{0,63}$` string, usually the host's morph alias
     *
     * @throws InvalidArgumentException when the type is malformed or the subject is bound to another channel
     */
    public function bind(SpaceId $space, string $channelId, string $subjectType, string $subjectId): void;
}
