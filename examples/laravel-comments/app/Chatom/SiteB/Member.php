<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Member extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'members';
}
