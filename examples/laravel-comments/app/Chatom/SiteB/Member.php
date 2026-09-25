<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;

final class Member extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'members';
}
