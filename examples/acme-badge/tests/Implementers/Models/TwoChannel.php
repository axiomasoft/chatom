<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'channels';
}
