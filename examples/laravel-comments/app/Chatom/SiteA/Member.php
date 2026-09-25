<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;

final class Member extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'members';
}
