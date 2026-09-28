<?php

declare(strict_types=1);

use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\Panel;

final class CrmPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('crm')
            ->tablePrefix('crm_chat')
            ->features(['threads' => true]);
    }
}
