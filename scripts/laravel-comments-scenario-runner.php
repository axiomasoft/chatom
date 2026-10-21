<?php

declare(strict_types=1);

/**
 * Scenario runner executed inside the packed Laravel application.
 * Tests own setup and assertions; the example tree stays a readable surface.
 */

use App\Chatom\HeaderActorProvider;
use App\Chatom\RecordingBroadcastDriver;
use App\Chatom\SiteA\Channel as SiteAChannel;
use App\Chatom\SiteA\Member as SiteAMember;
use App\Chatom\SiteA\Message as SiteAMessage;
use App\Chatom\SiteB\Channel as SiteBChannel;
use App\Chatom\SiteB\Member as SiteBMember;
use App\Chatom\SiteB\Message as SiteBMessage;
use App\Policies\CommentsChannelPolicy;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\ChatManager;
use Chatom\Facades\Chatom;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\Services\ScopeRehydrator;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$root = __DIR__;
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$report = [
    'optional_absent' => [],
    'ux01' => [],
    'ux03' => [],
    'ux05' => [],
    'snippets' => [],
    'install' => [],
];

$fail = static function (string $message): never {
    fwrite(STDERR, "scenario: {$message}\n");
    exit(1);
};

$assert = static function (bool $ok, string $message) use ($fail): void {
    if (! $ok) {
        $fail($message);
    }
};

$loaded = $app->getLoadedProviders();
$assert(isset($loaded['Chatom\\ChatomServiceProvider']), 'engine provider missing');
// Core-only: the webhooks package is not installed, so its plugin is not in the graph, nothing is bound and no
// config root exists.
$deliveryInactive = ! in_array('chatom.webhooks', $app->make(PluginContributions::class)->graph()->order, true)
    && ! InstalledVersions::isInstalled('axiomasoft/chatom-webhooks')
    && config('chatom-webhooks') === null;
$assert($deliveryInactive, 'delivery must stay inactive in core-only');
$assert(config('chatom.drivers.broadcast') === 'null', 'broadcast driver must stay null');
$assert(config('chatom.drivers.storage') === 'null', 'storage driver must stay null');
$assert(config('chatom.drivers.search') === 'null', 'search driver must stay null');
$assert(config('chatom.drivers.push') === 'null', 'push driver must stay null');
$assert(config('chatom.drivers.presence') === 'array', 'presence driver must stay array');
$assert(config('queue.default') === 'sync', 'queue must stay sync');
$assert(config('cache.default') !== 'redis', 'redis cache must stay unused');
$report['optional_absent'] = [
    'redis_cache' => config('cache.default') !== 'redis',
    'queue_sync' => config('queue.default') === 'sync',
    'broadcast_null' => config('chatom.drivers.broadcast') === 'null',
    'no_delivery_runtime' => $deliveryInactive,
];

$actor = $app->make(HeaderActorProvider::class)->resolveById('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
$assert($actor instanceof Actor, 'identity resolver must return Actor');
$actorRef = $app->make(ActorDirectory::class)->refOf($actor);

$commentsSpace = SpaceId::from('comments');
$comments = Chatom::channels()->create(new CreateChannel(
    type: 'messaging',
    createdBy: $actorRef,
    space: $commentsSpace,
    name: 'post-42',
));
$comment = Chatom::messages()->send(SendMessage::text(
    channel: $comments->id,
    sender: $actorRef,
    body: 'First comment on the post',
    space: $commentsSpace,
));
$history = Chatom::messages()->history(new MessageHistory(channel: $comments->id, space: $commentsSpace));
$assert(count($history->items) === 1, 'UX01 history must contain the comment');
$assert($history->items[0]->id->equals($comment->message->id), 'UX01 history key mismatch');

$httpSend = Request::create(
    uri: '/api/v1/chatom/channels/'.$comments->id->value.'/messages?space=comments',
    method: 'POST',
    parameters: [],
    cookies: [],
    files: [],
    server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CHATOM_ACTOR' => (string) $actor->getChatomId(),
        'CONTENT_TYPE' => 'application/json',
        'HTTP_CONTENT_TYPE' => 'application/json',
    ],
    content: json_encode(['body' => 'Second comment via HTTP'], JSON_THROW_ON_ERROR),
);
$httpResponse = $app->handle($httpSend);
$assert($httpResponse->getStatusCode() === 201, 'UX01 HTTP send expected 201, got '.$httpResponse->getStatusCode().' '.$httpResponse->getContent());
$app->terminate($httpSend, $httpResponse);
$report['ux01'] = [
    'channel_id' => $comments->id->value,
    'php_send' => true,
    'http_send' => true,
    'history' => count(Chatom::messages()->history(new MessageHistory(channel: $comments->id, space: $commentsSpace))->items),
];

$sharedId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

$seat = static function (string $space, Actor $sender, ActorRef $senderRef, string $channelId): void {
    $channelClass = $space === 'site_a' ? SiteAChannel::class : SiteBChannel::class;
    $memberClass = $space === 'site_a' ? SiteAMember::class : SiteBMember::class;
    $channelClass::query()->create([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => $senderRef->type,
        'created_by_id' => $senderRef->id,
        'name' => 'shared-name',
    ]);
    $memberClass::query()->create([
        'channel_id' => $channelId,
        'actor_type' => $senderRef->type,
        'actor_id' => $senderRef->id,
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);
};

$seat('site_a', $actor, $actorRef, $sharedId);
$seat('site_b', $actor, $actorRef, $sharedId);

$alphaMessage = Chatom::messages()->send(SendMessage::text(
    channel: ChannelId::from($sharedId),
    sender: $actorRef,
    body: 'alpha only',
    space: SpaceId::from('site_a'),
)->withClientMessageId('shared-space-key'));
$betaMessage = Chatom::messages()->send(SendMessage::text(
    channel: ChannelId::from($sharedId),
    sender: $actorRef,
    body: 'beta only',
    space: SpaceId::from('site_b'),
)->withClientMessageId('shared-space-key'));

$alphaModel = SiteAMessage::query()->find($alphaMessage->message->id->value);
$betaModel = SiteBMessage::query()->find($betaMessage->message->id->value);
$assert($alphaModel instanceof SiteAMessage, 'UX03 site_a must persist the space model');
$assert($betaModel instanceof SiteBMessage, 'UX03 site_b must persist the space model');
$assert(! SiteBMessage::query()->whereKey($alphaMessage->message->id->value)->exists(), 'UX03 alpha leaked into site_b');
$assert(DB::connection('site_a')->table('site_a_messages')->count() === 1, 'UX03 site_a message count');
$assert(DB::connection('site_b')->table('site_b_messages')->count() === 1, 'UX03 site_b message count');

$scopes = $app->make(ScopeResolver::class);
$alphaKey = $scopes->cacheKey('comments', 'site_a', $sharedId);
$betaKey = $scopes->cacheKey('comments', 'site_b', $sharedId);
$assert($alphaKey !== $betaKey, 'UX03 cache keys must include space');
Cache::put($alphaKey, 'a', 60);
Cache::put($betaKey, 'b', 60);
$assert(Cache::get($alphaKey) === 'a' && Cache::get($betaKey) === 'b', 'UX03 cache values crossed');

$restored = (new ReauthorizeScopedWork($scopes->identity(
    spaceId: 'site_a',
    actorId: $actorRef,
    channelId: $sharedId,
)->toArray()))->handle(
    $app->make(ScopeRehydrator::class),
    $app->make(ChannelRepository::class),
    $app->make(SpacePolicyResolver::class),
);
$assert($restored->identity->spaceId === 'site_a', 'UX03 job restored the wrong space');

$httpAlpha = Request::create(
    uri: '/api/v1/chatom/channels/'.$sharedId.'/messages?space=site_a',
    method: 'GET',
    server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CHATOM_ACTOR' => (string) $actor->getChatomId(),
    ],
);
$alphaList = $app->handle($httpAlpha);
$assert($alphaList->getStatusCode() === 200, 'UX03 HTTP site_a list failed: '.$alphaList->getContent());
$alphaPayload = json_decode((string) $alphaList->getContent(), true, 512, JSON_THROW_ON_ERROR);
$app->terminate($httpAlpha, $alphaList);
$bodies = array_column($alphaPayload['data'] ?? [], 'body');
$assert(in_array('alpha only', $bodies, true), 'UX03 HTTP site_a missing alpha body');
$assert(! in_array('beta only', $bodies, true), 'UX03 HTTP site_a leaked beta body');

$httpBeta = Request::create(
    uri: '/api/v1/chatom/channels/'.$sharedId.'/messages?space=site_b',
    method: 'GET',
    server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CHATOM_ACTOR' => (string) $actor->getChatomId(),
    ],
);
$betaList = $app->handle($httpBeta);
$assert($betaList->getStatusCode() === 200, 'UX03 HTTP site_b list failed: '.$betaList->getContent());
$betaPayload = json_decode((string) $betaList->getContent(), true, 512, JSON_THROW_ON_ERROR);
$app->terminate($httpBeta, $betaList);
$betaBodies = array_column($betaPayload['data'] ?? [], 'body');
$assert(in_array('beta only', $betaBodies, true), 'UX03 HTTP site_b missing beta body');
$assert(! in_array('alpha only', $betaBodies, true), 'UX03 HTTP site_b leaked alpha body');

$report['ux03'] = [
    'shared_channel_id' => $sharedId,
    'shared_channel_name' => 'shared-name',
    'site_a_connection' => $alphaModel->getConnectionName(),
    'site_b_connection' => $betaModel->getConnectionName(),
    'cache_keys_distinct' => true,
    'job_space' => $restored->identity->spaceId,
    'http_isolated' => true,
];

$channel = SiteAChannel::query()->find($sharedId);
$assert($channel instanceof SiteAChannel, 'UX05 channel model');
$resolvedPolicy = $app->make(SpacePolicyResolver::class)->forChannel($channel);
$assert($resolvedPolicy instanceof CommentsChannelPolicy, 'UX05 policy was not swapped');
$assert($resolvedPolicy->update($actor, $channel) === false, 'UX05 policy must deny update');

$blocked = false;

try {
    Chatom::messages()->send(SendMessage::text(
        channel: ChannelId::from($sharedId),
        sender: $actorRef,
        body: 'BLOCKED',
        space: SpaceId::from('site_a'),
    ));
} catch (MessageRejectedException $exception) {
    $blocked = $exception->reason() === RejectionCode::BlockedContent;
}
$assert($blocked, 'UX05 extra pipe did not reject BLOCKED');

$driver = $app->make(RecordingBroadcastDriver::class);
$assert($app->make(ChatManager::class)->broadcastDriver('recording') === $driver, 'UX05 recording plugin driver not resolved');
// Message publication belongs to the broadcasting package; the core-only install broadcasts presence and typing.
Chatom::realtime()->startTyping(new StartTyping(channel: ChannelId::from($sharedId), actor: $actorRef, space: SpaceId::from('site_a')));
$assert($driver->events !== [], 'UX05 driver recorded no events');
$events = array_column($driver->events, 'event');
$assert(array_filter($events, static fn (string $event): bool => str_contains($event, 'typing.started')) !== [], 'UX05 missing typing.started');

$report['ux05'] = [
    'identity' => HeaderActorProvider::class,
    'model' => SiteAChannel::class,
    'policy' => CommentsChannelPolicy::class,
    'driver' => RecordingBroadcastDriver::class,
    'pipe' => 'blocked_comment',
    'broadcast_events' => count($driver->events),
];

$lock = json_decode((string) file_get_contents($root.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$engineDist = null;
foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
    if (($package['name'] ?? '') === 'axiomasoft/chatom') {
        $engineDist = $package['dist']['type'] ?? $package['source']['type'] ?? null;

        break;
    }
}
$assert($engineDist === 'zip', 'engine must install from a zip artifact, got '.var_export($engineDist, true));
$assert(! is_link($root.'/vendor/axiomasoft/chatom'), 'engine vendor path must not be a symlink');

$report['snippets'] = [
    'create_channel' => 'messaging',
    'send_message' => true,
    'history' => true,
];
$report['install'] = [
    'provider' => 'Chatom\\ChatomServiceProvider',
    'config_cached' => $app->configurationIsCached(),
    'routes_cached' => $app->routesAreCached(),
    'engine_dist' => $engineDist,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
exit(0);
