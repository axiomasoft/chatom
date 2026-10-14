<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space channels model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'channels';
}
