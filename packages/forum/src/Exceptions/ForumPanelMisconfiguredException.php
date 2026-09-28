<?php

declare(strict_types=1);

namespace Chatom\Forum\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Thrown fail-fast (config-honesty, F4) when config('chatom-forum.panel') names a panel the
 * forum cannot run on. The forum runs on its OWN chatom panel so its
 * channels/messages/members are isolated from the default messenger; pointing it at
 * the shared 'default' panel is a distinct, unsupported scenario in v1 (the per-panel
 * table-map naming and the need to not clobber the core default panel preclude it).
 * A clear exception at registration beats a silent UnknownPanelException at first use.
 */
final class ForumPanelMisconfiguredException extends ChatomException
{
    public static function sharesDefaultPanel(): self
    {
        return new self(
            "config('chatom-forum.panel') must be a DEDICATED panel name (e.g. 'forum'), not 'default'. "
            .'The forum runs on its own chatom panel so its channels/messages/members stay isolated '
            .'from the default chat messenger; sharing the default panel is not supported in v1.',
        );
    }

    public static function sharedCompanionTable(string $panelId, string $otherId, string $table): self
    {
        return new self(
            "Panel [{$panelId}] would share forum companion table [{$table}] on the same connection as [{$otherId}]. "
            .'Dedicated panels fail closed; an alias of one storage namespace or a distinct connection is required.',
        );
    }
}
