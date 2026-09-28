<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Channels\Models\Channel as BaseChannel;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Channel extends BaseChannel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'channels';
}
