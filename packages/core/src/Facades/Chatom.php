<?php

declare(strict_types=1);

namespace Chatom\Facades;

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\ReadState\ReadReceiptService;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceRegistry;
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
 * @method static Space space(string $name = 'default')
 * @method static SpaceRegistry spaces()
 * @method static void registerSpace(ChatSpaceProvider|Space $space)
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
