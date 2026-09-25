<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Models\Channels\Channel as BaseChannel;
use Chatom\Models\Concerns\HasChatomPanel;

final class Channel extends BaseChannel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'channels';
}
