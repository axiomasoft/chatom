<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoMention extends Mention
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'mentions';
}
