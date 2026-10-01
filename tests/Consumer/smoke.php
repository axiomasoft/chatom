<?php

declare(strict_types=1);

/**
 * Artifact-consumer smoke: discovery, container boot, config, migrations, one route listing.
 * Executed inside a disposable Laravel application (not the monorepo testbench).
 */

use App\Models\User;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

$root = __DIR__;

$autoload = $root.'/vendor/autoload.php';
$bootstrap = $root.'/bootstrap/app.php';

if (! is_file($autoload) || ! is_file($bootstrap)) {
    fwrite(STDERR, "smoke: missing vendor/autoload.php or bootstrap/app.php\n");
    exit(1);
}

require $autoload;

try {
    $app = require $bootstrap;
    /** @var Kernel $kernel */
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();

    $requiredProviders = array_values(array_filter(
        explode(',', getenv('CHATOM_SMOKE_PROVIDERS') ?: 'Chatom\\ChatomServiceProvider'),
        static fn (string $class): bool => $class !== '',
    ));

    $loaded = $app->getLoadedProviders();
    foreach ($requiredProviders as $provider) {
        if (! isset($loaded[$provider])) {
            fwrite(STDERR, "smoke: provider not loaded: {$provider}\n");
            exit(1);
        }
    }

    if ($app->make('config')->get('chatom') === null) {
        fwrite(STDERR, "smoke: chatom config is missing\n");
        exit(1);
    }

    foreach (['chatom:doctor', 'chatom:repair'] as $command) {
        if (! array_key_exists($command, Artisan::all())) {
            fwrite(STDERR, "smoke: missing core command {$command}\n");
            exit(1);
        }
    }

    if ($kernel->call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
        fwrite(STDERR, "smoke: migrations failed\n");
        exit(1);
    }

    // Exercise an optional event through the packed core. Boot alone would not
    // catch a core service still referring to a class moved to chatom-delivery.
    if (! isset($loaded['Chatom\\Webhooks\\WebhooksServiceProvider'])) {
        OutboundIntent::stage(
            space: $app->make(SpaceRegistry::class)->get('default'),
            event: OutboxEvent::MessageCreated,
            eventId: 'consumer-smoke:event',
            payload: ['channel_id' => 'consumer-smoke'],
            topic: 'consumer-smoke',
        );

        if (! isset($loaded['Chatom\\Attachments\\AttachmentsServiceProvider'])) {
            $actor = new class extends User implements Actor
            {
                public function getChatomId(): string
                {
                    return '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
                }

                public function getChatomName(): string
                {
                    return 'Core actor';
                }

                public function getChatomAvatar(): ?string
                {
                    return null;
                }
            };

            $channel = $app->make(ChannelService::class)->create(new CreateChannelInput(
                type: 'messaging',
                createdBy: ActorRef::of('user', $actor->getChatomId()),
            ));
            $messages = $app->make(MessageService::class);
            $message = $messages->send(new SendMessageInput(
                channelId: (string) $channel->getKey(),
                sender: $actor,
                body: 'core only',
            ));
            $messages->purge($message);
        }
    }

    $routes = Route::getRoutes();
    $prefix = (string) $app->make('config')->get('chatom.route.prefix', 'api/chatom');
    $matched = 0;
    foreach ($routes as $route) {
        if (str_starts_with($route->uri(), $prefix)) {
            $matched++;
        }
    }

    if ($matched < 1) {
        fwrite(STDERR, "smoke: expected at least one route under prefix {$prefix}\n");
        exit(1);
    }

    fwrite(STDOUT, 'smoke: ok providers='.count($requiredProviders)." routes={$matched}\n");
    $definitions = $app->make(RuntimeDefinitions::class);
    fwrite(STDOUT, "chatom-definitions-digest={$definitions->digest}\n");
    fwrite(STDOUT, 'chatom-settings='.count($definitions->settings)."\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'smoke: failed '.$exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
exit(0);
