<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Member extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'members';
}
