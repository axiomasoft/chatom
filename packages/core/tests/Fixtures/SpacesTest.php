<?php

declare(strict_types=1);

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class CrmSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('crm')
            ->tablePrefix('crm_chat')
            ->features(['threads' => true]);
    }
}
