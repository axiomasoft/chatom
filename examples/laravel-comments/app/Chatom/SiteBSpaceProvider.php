<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Chatom\SiteB\Channel;
use App\Chatom\SiteB\Member;
use App\Chatom\SiteB\Message;
use App\Chatom\SiteB\Reaction;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class SiteBSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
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
