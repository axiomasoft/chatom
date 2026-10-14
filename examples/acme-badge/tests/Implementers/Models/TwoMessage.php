<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'messages';
}
