<?php

declare(strict_types=1);

namespace Chatom\Documents\Enums;

use Chatom\Attributes\Spi;

/** Where a document node sits: on its own line between blocks, or inside a paragraph. */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum NodeKind: string
{
    case Block = 'block';
    case Inline = 'inline';
}
