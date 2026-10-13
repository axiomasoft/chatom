<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces\Bound;

use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space channels model of the "beta" fixture space (feasibility D10): the generated-subclass shape of chatom:make-space. */
final class BetaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'channels';
}
