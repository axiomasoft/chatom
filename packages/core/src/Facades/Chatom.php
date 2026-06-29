<?php

declare(strict_types=1);

namespace Chatom\Facades;

use Chatom\Channels\ChannelService;
use Chatom\Members\ReadReceiptService;
use Chatom\Messages\MessageService;
use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Presence\PresenceService;
use Chatom\Presence\TypingService;
use Chatom\Reactions\ReactionService;
use Illuminate\Support\Facades\Facade;

/**
 * Static gateway to the chatom root manager (Appendix C). Resolves the 'chatom'
 * singleton so consumers can call Chatom::messages()->send(...) without injecting
 * the manager. Behaviour lives in the services behind the manager, not here.
 *
 * @method static ChannelService channels()
 * @method static MessageService messages()
 * @method static ReactionService reactions()
 * @method static ReadReceiptService readReceipts()
 * @method static TypingService typing()
 * @method static PresenceService presence()
 * @method static Panel panel(string $name = 'default')
 * @method static PanelRegistry panels()
 * @method static void registerPanel(ChatPanelProvider|Panel $panel)
 *
 * @see \Chatom\Chatom
 */
final class Chatom extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'chatom';
    }
}
