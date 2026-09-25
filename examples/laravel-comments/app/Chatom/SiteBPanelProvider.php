<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Chatom\SiteB\Channel;
use App\Chatom\SiteB\Member;
use App\Chatom\SiteB\Message;
use App\Chatom\SiteB\Reaction;
use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;

final class SiteBPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('site_b')
            ->connection('site_b')
            ->tablePrefix('site_b')
            ->channelType('messaging')
            ->models([
                'channel' => Channel::class,
                'member' => Member::class,
                'message' => Message::class,
                'reaction' => Reaction::class,
            ])
            ->feature('attachments', false);
    }
}
