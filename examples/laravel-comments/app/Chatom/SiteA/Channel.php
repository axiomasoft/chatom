<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Channels\Models\Channel as BaseChannel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Channel extends BaseChannel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_a';

    protected string $chatomEntity = 'channels';
}
