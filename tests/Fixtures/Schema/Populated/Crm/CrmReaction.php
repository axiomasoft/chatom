<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space reactions model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmReaction extends Reaction
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'reactions';
}
