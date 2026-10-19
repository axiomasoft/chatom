<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/**
 * The built-in default space with table overrides a host kept after it removed the package that owned the tables:
 * `polls` belongs to the poll package, `pols` to nobody.
 */
final class LegacyTablesDefaultSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('default')->channelType('messaging')->tables(['polls' => 'legacy_polls', 'pols' => 'legacy_pols']);
    }
}
