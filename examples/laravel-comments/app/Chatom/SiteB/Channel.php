<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Models\Channels\Channel as BaseChannel;
use Chatom\Models\Concerns\HasChatomPanel;

final class Channel extends BaseChannel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'channels';
}
