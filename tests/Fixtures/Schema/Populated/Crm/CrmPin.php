<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space pins model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmPin extends Pin
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'pins';
}
