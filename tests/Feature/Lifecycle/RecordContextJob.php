<?php

declare(strict_types=1);

namespace Chatom\Tests\Feature\Lifecycle;

use Chatom\Actors\Data\ActorRef;
use Chatom\ChatManager;
use Chatom\Chatom;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Facades\Chatom as ChatomFacade;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\PresenceOf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;

final class RecordContextJob implements ShouldQueue
{
    use Queueable;

    /** @var list<array{manager: ChatManager, definitions: RuntimeDefinitions, chatom: Chatom, leaked: bool}> */
    public static array $seen = [];

    public function __construct(private readonly bool $restart = false) {}

    public function handle(ChatManager $manager, RuntimeDefinitions $definitions, Chatom $chatom): void
    {
        $actor = ActorRef::of('user', '11111111-1111-7111-8111-111111111111');
        $leaked = ChatomFacade::realtime()->isOnline(new PresenceOf($actor));
        ChatomFacade::realtime()->heartbeat(new Heartbeat($actor));
        // Keep objects alive: freed object ids can be reused by the next job.
        self::$seen[] = compact('manager', 'definitions', 'chatom', 'leaked');

        if ($this->restart) {
            Artisan::call('queue:restart');
        }
    }
}
