<?php

declare(strict_types=1);

namespace App\Chatom;

use App\Models\Post;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class CommentsSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('comments')
            ->aliasOf('default')
            ->host(Post::class)
            ->channelType('messaging');
    }
}
