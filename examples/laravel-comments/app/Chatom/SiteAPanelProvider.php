<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Chatom\Pipes\RejectBlankComment;
use App\Chatom\SiteA\Channel;
use App\Chatom\SiteA\Member;
use App\Chatom\SiteA\Message;
use App\Chatom\SiteA\Reaction;
use App\Policies\CommentsChannelPolicy;
use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\Panel;

final class SiteAPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('site_a')
            ->connection('site_a')
            ->tablePrefix('site_a')
            ->channelType('messaging')
            ->models([
                'channel' => Channel::class,
                'member' => Member::class,
                'message' => Message::class,
                'reaction' => Reaction::class,
            ])
            ->feature('attachments', false)
            ->policies([
                'channel' => CommentsChannelPolicy::class,
            ])
            ->driver('broadcast', 'recording')
            ->pipes([
                RejectBlankComment::class,
            ]);
    }
}
