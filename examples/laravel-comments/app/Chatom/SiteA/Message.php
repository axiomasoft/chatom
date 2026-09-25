<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message as BaseMessage;

final class Message extends BaseMessage
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'messages';
}
