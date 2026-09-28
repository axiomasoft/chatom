<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Member extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_a';

    protected string $chatomEntity = 'members';
}
