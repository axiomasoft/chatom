<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoPin extends Pin
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'pins';
}
