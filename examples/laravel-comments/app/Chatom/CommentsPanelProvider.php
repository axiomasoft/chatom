<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Models\Post;
use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;

final class CommentsPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('comments')
            ->aliasOf('default')
            ->host(Post::class)
            ->channelType('messaging');
    }
}
