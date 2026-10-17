<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space members model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'members';
}
