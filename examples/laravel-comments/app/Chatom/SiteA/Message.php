<?php

declare(strict_types=1);

namespace App\Chatom\SiteA;

use Chatom\Messages\Models\Message as BaseMessage;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

final class Message extends BaseMessage
{
    use HasChatomPanel;

    protected string $chatomPanel = 'site_a';

    protected string $chatomEntity = 'messages';
}
