<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space messages model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'messages';
}
