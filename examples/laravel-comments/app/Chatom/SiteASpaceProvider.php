<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Chatom\Pipes\RejectBlankComment;
use App\Chatom\SiteA\Channel;
use App\Chatom\SiteA\Member;
use App\Chatom\SiteA\Message;
use App\Chatom\SiteA\Reaction;
use App\Policies\CommentsChannelPolicy;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class SiteASpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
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
            ->stage(StageDefinition::make('comments.reject-blank')->for('message.send')->in(Phase::Validate)->handledBy(RejectBlankComment::class));
    }
}
