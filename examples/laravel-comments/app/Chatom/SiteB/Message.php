<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Messages\Models\Message as BaseMessage;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class Message extends BaseMessage
{
    use HasChatomSpace;

    protected string $chatomSpace = 'site_b';

    protected string $chatomEntity = 'messages';
}
