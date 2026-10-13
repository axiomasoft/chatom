<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces\Bound;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space messages model of the "beta" fixture space (feasibility D10): the generated-subclass shape of chatom:make-space. */
final class BetaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'messages';
}
