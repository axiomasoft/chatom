<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Member extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_b';

    protected string $chatomEntity = 'members';
}
