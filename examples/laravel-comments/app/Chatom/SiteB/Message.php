<?php

declare(strict_types=1);

namespace App\Chatom\SiteB;

use Chatom\Messages\Models\Message as BaseMessage;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Message extends BaseMessage
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_b';

    protected string $chatomEntity = 'messages';
}
