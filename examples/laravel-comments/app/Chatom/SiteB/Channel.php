<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Channels\Models\Channel as BaseChannel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Channel extends BaseChannel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_b';

    protected string $chatomEntity = 'channels';
}
