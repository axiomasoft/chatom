<?php

declare(strict_types=1);

namespace Chatom\Forum\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Thrown fail-fast (config-honesty, F4) when config('chatom-forum.space') names a space the
 * forum cannot run on. The forum runs on its OWN chatom space so its
 * channels/messages/members are isolated from the default messenger; pointing it at
 * the shared 'default' space is a distinct, unsupported scenario in v1 (the per-space
 * table-map naming and the need to not clobber the core default space preclude it).
 * A clear exception at registration beats a silent UnknownSpaceException at first use.
 */
final class ForumSpaceMisconfiguredException extends ChatomException
{
    public static function sharesDefaultSpace(): self
    {
        return new self(
            "config('chatom-forum.space') must be a DEDICATED space name (e.g. 'forum'), not 'default'. "
            .'The forum runs on its own chatom space so its channels/messages/members stay isolated '
            .'from the default chat messenger; sharing the default space is not supported in v1.',
        );
    }

    public static function sharedCompanionTable(string $spaceId, string $otherId, string $table): self
    {
        return new self(
            "Space [{$spaceId}] would share forum companion table [{$table}] on the same connection as [{$otherId}]. "
            .'Dedicated spaces fail closed; an alias of one storage namespace or a distinct connection is required.',
        );
    }
}
