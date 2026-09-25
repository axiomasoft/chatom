<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message as BaseMessage;

final class Message extends BaseMessage
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'messages';
}
