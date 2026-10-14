<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers;

use Chatom\Spaces\Contracts\SpaceSelector;
use Illuminate\Http\Request;

/** Picks the space of a request from the X-Acme-Space header; no header = the default space. */
final readonly class HeaderSpaceSelector implements SpaceSelector
{
    public function select(Request $incoming): ?string
    {
        $space = $incoming->header('X-Acme-Space');

        return is_string($space) && $space !== '' ? $space : null;
    }
}
