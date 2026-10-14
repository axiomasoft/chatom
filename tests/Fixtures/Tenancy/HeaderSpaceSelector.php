<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Tenancy;

use Chatom\Spaces\Contracts\SpaceSelector;
use Illuminate\Http\Request;

/** A host space selector that reads the space from a header instead of the `space` input. */
final readonly class HeaderSpaceSelector implements SpaceSelector
{
    public function select(Request $request): ?string
    {
        $space = $request->header('X-Chatom-Space');

        return is_string($space) && $space !== '' ? $space : null;
    }
}
