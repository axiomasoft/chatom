<?php

declare(strict_types=1);

use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;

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
