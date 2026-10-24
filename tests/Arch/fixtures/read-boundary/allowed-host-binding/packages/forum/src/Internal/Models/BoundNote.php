<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Source probe: a host model definition with only the approved space-binding hooks. Never executed. */
final class BoundNote extends Message
{
    use HasChatomSpace;

    protected string $chatomEntity = 'messages';

    protected function chatomSpaceName(): string
    {
        return 'forum';
    }
}
