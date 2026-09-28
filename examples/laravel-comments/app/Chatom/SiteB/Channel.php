<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Channels\Models\Channel as BaseChannel;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Channel extends BaseChannel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'channels';
}
