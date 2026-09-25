<?php

declare(strict_types=1);

namespace Chatom\Facades;

use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Services\Channels\ChannelService;
use Chatom\Services\Members\ReadReceiptService;
use Chatom\Services\Messages\MessageService;
use Chatom\Services\Pins\PinService;
use Chatom\Services\Presence\PresenceService;
use Chatom\Services\Presence\TypingService;
use Chatom\Services\Reactions\ReactionService;
use Illuminate\Support\Facades\Facade;

/**
 * Static gateway to the chatom root manager (Appendix C). Resolves the 'chatom'
 * singleton so consumers can call Chatom::messages()->send(...) without injecting
 * the manager. Behaviour lives in the services behind the manager, not here.
 *
 * @method static ChannelService channels()
 * @method static MessageService messages()
 * @method static ReactionService reactions()
 * @method static PinService pins()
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
