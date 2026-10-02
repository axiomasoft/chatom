<?php

declare(strict_types=1);

namespace Chatom\Documents\Enums;

use Chatom\Attributes\Spi;

/** Where the state of a document node lives. */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum NodeStorage: string
{
    /** The whole payload lives in the node attrs: no row, no join. */
    case Inline = 'inline';

    /** State lives in a typed per-kind child table keyed by the node's instanceId. */
    case ChildState = 'child_state';

    /** The node points at data stored elsewhere (e.g. media of the message) and carries no state of its own: no row, no join. */
    case External = 'external';
}
