<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoReaction extends Reaction
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'reactions';
}
