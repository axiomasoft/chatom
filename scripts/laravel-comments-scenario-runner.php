<?php

declare(strict_types=1);

/**
 * Scenario runner executed inside the packed Laravel application.
 * Tests own setup and assertions; the example tree stays a readable surface.
 */

use App\Chatom\HeaderUserResolver;
use App\Chatom\RecordingBroadcastDriver;
use App\Chatom\SiteA\Channel as SiteAChannel;
use App\Chatom\SiteA\Member as SiteAMember;
use App\Chatom\SiteA\Message as SiteAMessage;
use App\Chatom\SiteB\Channel as SiteBChannel;
use App\Chatom\SiteB\Member as SiteBMember;
use App\Chatom\SiteB\Message as SiteBMessage;
use App\Policies\CommentsChannelPolicy;
use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Authorization\Policies\PanelPolicyResolver;
use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\ChatManager;
use Chatom\Facades\Chatom;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Internal\Services\ScopeRehydrator;
use Chatom\Spaces\ScopeResolver;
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
$assert(! isset($loaded['Chatom\\Webhooks\\WebhooksServiceProvider']), 'delivery must be absent in core-only');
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
    'no_delivery_provider' => ! isset($loaded['Chatom\\Webhooks\\WebhooksServiceProvider']),
];

$actor = $app->make(HeaderUserResolver::class)->resolveById('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
$assert($actor instanceof Chatable, 'identity resolver must return Chatable');

$comments = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $actor->getChatomId(),
    panel: 'comments',
    name: 'post-42',
));
$comment = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $comments->getKey(),
    sender: $actor,
    body: 'First comment on the post',
    panel: 'comments',
));
$history = Chatom::messages()->history($comments);
$assert(count($history->items()) === 1, 'UX01 history must contain the comment');
$assert((string) $history->items()[0]->getKey() === (string) $comment->getKey(), 'UX01 history key mismatch');

$httpSend = Request::create(
    uri: '/api/v1/chatom/channels/'.$comments->getKey().'/messages?panel=comments',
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
    'channel_id' => (string) $comments->getKey(),
    'php_send' => true,
    'http_send' => true,
    'history' => count(Chatom::messages()->history($comments)->items()),
];

$sharedId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

$seat = static function (string $panel, Chatable $sender, string $channelId): void {
    $channelClass = $panel === 'site_a' ? SiteAChannel::class : SiteBChannel::class;
    $memberClass = $panel === 'site_a' ? SiteAMember::class : SiteBMember::class;
    $channelClass::query()->create([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
        'name' => 'shared-name',
    ]);
    $memberClass::query()->create([
        'channel_id' => $channelId,
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);
};

$seat('site_a', $actor, $sharedId);
$seat('site_b', $actor, $sharedId);

$alphaMessage = Chatom::messages()->send(new SendMessageData(
    channelId: $sharedId,
    sender: $actor,
    body: 'alpha only',
    panel: 'site_a',
    clientMessageId: 'shared-panel-key',
));
$betaMessage = Chatom::messages()->send(new SendMessageData(
    channelId: $sharedId,
    sender: $actor,
    body: 'beta only',
    panel: 'site_b',
    clientMessageId: 'shared-panel-key',
));

$assert($alphaMessage instanceof SiteAMessage, 'UX03 site_a must persist the panel model');
$assert($betaMessage instanceof SiteBMessage, 'UX03 site_b must persist the panel model');
$assert(SiteAMessage::query()->whereKey($alphaMessage->getKey())->exists(), 'UX03 alpha row missing');
$assert(! SiteBMessage::query()->whereKey($alphaMessage->getKey())->exists(), 'UX03 alpha leaked into site_b');
$assert(DB::connection('site_a')->table('site_a_messages')->count() === 1, 'UX03 site_a message count');
$assert(DB::connection('site_b')->table('site_b_messages')->count() === 1, 'UX03 site_b message count');

$scopes = $app->make(ScopeResolver::class);
$alphaKey = $scopes->cacheKey('comments', 'site_a', $sharedId);
$betaKey = $scopes->cacheKey('comments', 'site_b', $sharedId);
$assert($alphaKey !== $betaKey, 'UX03 cache keys must include panel');
Cache::put($alphaKey, 'a', 60);
Cache::put($betaKey, 'b', 60);
$assert(Cache::get($alphaKey) === 'a' && Cache::get($betaKey) === 'b', 'UX03 cache values crossed');

$restored = (new ReauthorizeScopedWork($scopes->identity(
    panelId: 'site_a',
    actorId: (string) $actor->getChatomId(),
    channelId: $sharedId,
)->toArray()))->handle(
    $app->make(ScopeRehydrator::class),
    $app->make(ChannelRepository::class),
    $app->make(PanelPolicyResolver::class),
);
$assert($restored->identity->panelId === 'site_a', 'UX03 job restored the wrong panel');

$httpAlpha = Request::create(
    uri: '/api/v1/chatom/channels/'.$sharedId.'/messages?panel=site_a',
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
    uri: '/api/v1/chatom/channels/'.$sharedId.'/messages?panel=site_b',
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
    'site_a_connection' => $alphaMessage->getConnectionName(),
    'site_b_connection' => $betaMessage->getConnectionName(),
    'cache_keys_distinct' => true,
    'job_panel' => $restored->identity->panelId,
    'http_isolated' => true,
];

$channel = SiteAChannel::query()->find($sharedId);
$assert($channel instanceof SiteAChannel, 'UX05 channel model');
$resolvedPolicy = $app->make(PanelPolicyResolver::class)->forChannel($channel);
$assert($resolvedPolicy instanceof CommentsChannelPolicy, 'UX05 policy was not swapped');
$assert($resolvedPolicy->update($actor, $channel) === false, 'UX05 policy must deny update');

$blocked = false;

try {
    Chatom::messages()->send(new SendMessageData(
        channelId: $sharedId,
        sender: $actor,
        body: 'BLOCKED',
        panel: 'site_a',
    ));
} catch (MessageRejectedException $exception) {
    $blocked = $exception->reason() === 'blocked_comment';
}
$assert($blocked, 'UX05 extra pipe did not reject BLOCKED');

$driver = $app->make(RecordingBroadcastDriver::class);
$assert($app->make(ChatManager::class)->broadcastDriver('recording') === $driver, 'UX05 ChatManager extend failed');
$assert($driver->events !== [], 'UX05 driver recorded no events');
$events = array_column($driver->events, 'event');
$assert(in_array('message.created', $events, true), 'UX05 missing message.created');

$report['ux05'] = [
    'identity' => HeaderUserResolver::class,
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
