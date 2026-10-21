<?php

declare(strict_types=1);

/**
 * Packed-consumer smoke (O3.5, G1/G9), run inside a disposable Laravel application that installed the
 * `axiomasoft/chatom` archive no-dev (scripts/test-consumer-install.sh), never inside the monorepo.
 *
 * Every profile: the discovered providers boot, exactly the packages of CHATOM_PACKAGES (their plugin ids) register
 * and the others leave no route, command, config root, plugin or migration path; send, history and read work;
 * `chatom:relay` succeeds; `chatom:doctor --json` reports no error. Each active module then runs one operation of its
 * own: poll vote, attachments upload, voice-message upload through the fake probe, webhook register + relay with a
 * faked HTTP endpoint, forum create-topic over HTTP.
 *
 * The first three lines (providers/routes, definitions digest, settings count) and the module lines are
 * deterministic, so the script compares runs uncached, after `optimize` and after `optimize:clear`.
 */

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Enums\WebhookEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

$root = __DIR__;
$autoload = $root.'/vendor/autoload.php';
$bootstrap = $root.'/bootstrap/app.php';

if (! is_file($autoload) || ! is_file($bootstrap)) {
    fwrite(STDERR, "smoke: missing vendor/autoload.php or bootstrap/app.php\n");
    exit(1);
}

require $autoload;

/** Module owner => [plugin id, route-name prefix, command prefix, config root, migrations directory]. */
const SMOKE_PACKAGES = [
    'attachments' => ['chatom.attachments', 'chatom.channels.attachments', 'chatom:attachments:', 'chatom-attachments', 'chatom-attachments/database/migrations'],
    'voice-message' => ['chatom.voice-message', null, null, 'chatom-voice-message', null],
    'poll' => ['chatom.poll', null, null, null, 'chatom-poll/database/migrations'],
    'webhooks' => ['chatom.webhooks', null, 'chatom:webhooks:', 'chatom-webhooks', 'chatom-webhooks/database/migrations'],
    'forum' => ['chatom.forum', 'chatom.forum.', 'chatom:forum:', 'chatom-forum', null],
];

final readonly class SmokeActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Consumer smoke';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class SmokeActors implements ActorProvider
{
    public function type(): string
    {
        return 'smoke';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string|int $id): Actor => new SmokeActor((string) $id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof SmokeActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Smoke-Actor');

        return is_string($id) && $id !== '' ? new SmokeActor($id) : null;
    }
}

function smokeCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $options */
function smokeCommand(string $command, array $options = []): string
{
    $code = Artisan::call($command, $options);
    $output = trim(Artisan::output());
    smokeCheck($code === 0, "{$command} exited {$code}: {$output}");

    return $output;
}

/** A file with real bytes, so the server-side MIME detection sees what a browser would upload. */
function smokeUpload(string $name, string $mime, string $bytes): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'chatom-smoke');
    smokeCheck($path !== false && file_put_contents($path, $bytes) !== false, 'Cannot write the upload fixture.');

    return new UploadedFile($path, $name, $mime, null, true);
}

/** 44-byte PCM WAV header plus 8 samples: finfo reports audio/x-wav, so the upload is MediaKind::Voice. */
function smokeWav(): string
{
    $data = str_repeat("\x00\x00", 8);

    return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($data)).$data;
}

try {
    /** @var Application $app */
    $app = require $bootstrap;
    /** @var Kernel $kernel */
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();

    $packages = array_values(array_filter(explode(',', (string) getenv('CHATOM_PACKAGES')), static fn (string $id): bool => $id !== ''));
    $requiredProviders = array_values(array_filter(
        explode(',', getenv('CHATOM_SMOKE_PROVIDERS') ?: 'Chatom\\ChatomServiceProvider'),
        static fn (string $class): bool => $class !== '',
    ));
    $loaded = $app->getLoadedProviders();

    foreach ($requiredProviders as $provider) {
        smokeCheck(isset($loaded[$provider]), "provider not loaded: {$provider}");
    }
    smokeCheck(is_array($app->make('config')->get('chatom')), 'chatom config is missing');
    smokeCheck(array_values((array) $app->make('config')->get('chatom.plugins.disabled', [])) === [], 'chatom.plugins.disabled lists a package the profile did not install');

    // Exactly the installed packages register; an absent one leaves nothing a request, a command or migrate could reach.
    $graph = $app->make(PluginContributions::class)->graph()->order;
    $routeNames = array_values(array_filter(array_map(static fn ($route): ?string => $route->getName(), iterator_to_array(Route::getRoutes()))));
    $commands = array_keys(Artisan::all());
    $migrations = array_map(static fn (string $path): string => str_replace('\\', '/', realpath($path) ?: $path), $app->make('migrator')->paths());

    foreach (SMOKE_PACKAGES as $owner => [$id, $route, $command, $config, $database]) {
        $active = in_array($id, $packages, true);
        smokeCheck(in_array($id, $graph, true) === $active, "{$owner}: plugin registered=".var_export(! $active, true));

        if ($route !== null) {
            $found = array_filter($routeNames, static fn (string $name): bool => str_starts_with($name, $route));
            smokeCheck(($found !== []) === $active, "{$owner}: routes ".($active ? 'missing' : 'left behind: '.implode(', ', $found)));
        }

        if ($command !== null && ! $active) {
            $found = array_filter($commands, static fn (string $name): bool => str_starts_with($name, $command));
            smokeCheck($found === [], "{$owner}: commands left behind: ".implode(', ', $found));
        }

        if ($config !== null) {
            smokeCheck(($app->make('config')->get($config) !== null) === $active, "{$owner}: config root {$config} ".($active ? 'missing' : 'left behind'));
        }

        if ($database !== null) {
            $found = array_filter($migrations, static fn (string $path): bool => str_ends_with($path, $database));
            smokeCheck(($found !== []) === $active, "{$owner}: migration path ".($active ? 'missing' : 'left behind'));
        }
    }

    foreach (['chatom:doctor', 'chatom:repair', 'chatom:relay', 'chatom:install'] as $command) {
        smokeCheck(in_array($command, $commands, true), "missing core command {$command}");
    }
    smokeCommand('migrate', ['--force' => true, '--no-interaction' => true]);

    $prefix = (string) $app->make('config')->get('chatom.route.prefix', 'api/chatom');
    $matched = count(array_filter(iterator_to_array(Route::getRoutes()), static fn ($route): bool => str_starts_with($route->uri(), $prefix)));
    smokeCheck($matched > 0, "expected at least one route under prefix {$prefix}");

    $definitions = $app->make(RuntimeDefinitions::class);
    fwrite(STDOUT, 'smoke: ok providers='.count($requiredProviders)." routes={$matched}\n");
    fwrite(STDOUT, "chatom-definitions-digest={$definitions->digest}\n");
    fwrite(STDOUT, 'chatom-settings='.count($definitions->settings)."\n");

    // Operations: a smoke actor type and null realtime transports (G1: no broadcaster is required).
    ChatomConfig::set('chatom.actors.providers', [SmokeActors::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    // The skeleton's .env queues on the database; the smoke runs relayed jobs (webhook delivery) in this process.
    $app->make('config')->set('queue.default', 'sync');
    $actor = new SmokeActor('owner');

    if (in_array('chatom.voice-message', $packages, true)) {
        // The ffprobe binary is a documented runtime requirement of the module; the fake probe stands in for it before
        // any upload service is built.
        $app->bind(MediaProbes::class, static fn (Application $app): MediaProbes => new MediaProbes($app, [MediaKind::Voice->value => FakeMediaProbe::class]));
    }
    $ref = ActorRef::of('smoke', 'owner');

    $channel = $app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $ref, name: 'consumer-smoke-'.bin2hex(random_bytes(4))));
    $messages = $app->make(Messages::class);
    $sent = $messages->send(new SendMessage(channel: $channel->id, sender: $ref, content: MessageDocument::fromPlainText('consumer smoke')))->message;
    $history = $messages->history(new MessageHistory(channel: $channel->id));
    smokeCheck(in_array($sent->id->value, array_map(static fn ($view): string => (string) $view->id->value, $history->items), true), 'history does not list the sent message');
    $app->make(ReadState::class)->markRead(new MarkRead(channel: $channel->id, reader: $ref));
    smokeCheck($app->make(ReadState::class)->unreadCount(new UnreadCount(channel: $channel->id, actor: $ref)) === 0, 'read did not clear the unread count');
    fwrite(STDOUT, "core: send=ok history=ok read=ok\n");

    // Webhooks: a faked public endpoint (DNS pinned to a public address, HTTP faked) receives the relayed message.
    if (in_array('chatom.webhooks', $packages, true)) {
        $app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['https://hooks.smoke.test/*' => Http::response('', 200)]);
        $app->make(WebhookEndpoints::class)->register(new RegisterWebhookEndpoint('https://hooks.smoke.test/receive', [WebhookEvent::MessageCreated]));
        $messages->send(new SendMessage(channel: $channel->id, sender: $ref, content: MessageDocument::fromPlainText('webhook smoke')));
    }

    smokeCommand('chatom:relay');

    if (in_array('chatom.webhooks', $packages, true)) {
        $delivered = array_filter(Http::recorded()->all(), static fn (array $pair): bool => $pair[0]->url() === 'https://hooks.smoke.test/receive' && $pair[0]->hasHeader('webhook-signature'));
        smokeCheck($delivered !== [], 'the relayed message.created was not delivered to the webhook endpoint');
        fwrite(STDOUT, "webhooks: register=ok relay=ok delivered=ok\n");
    } else {
        fwrite(STDOUT, "core: relay=ok\n");
    }

    if (in_array('chatom.poll', $packages, true)) {
        $instance = 'smoke-poll';
        $poll = $messages->send(new SendMessage(channel: $channel->id, sender: $ref, content: MessageDocument::fromArray(['type' => 'doc', 'content' => [[
            'type' => 'extension',
            'attrs' => ['ext' => 'chatom.poll', 'instanceId' => $instance, 'version' => 1, 'fallbackText' => '[poll] Pick one',
                'data' => ['question' => 'Pick one', 'options' => [['id' => 'A', 'label' => 'Alpha'], ['id' => 'B', 'label' => 'Beta']], 'allowMultiselect' => false]],
        ]]])))->message;
        $before = PollVote::query()->count();
        $app->make(ExtensionActionService::class)->act(Message::query()->findOrFail($poll->id->value), $instance, 'vote', 'A', $actor);
        smokeCheck(PollVote::query()->count() === $before + 1, 'the poll vote was not recorded');
        fwrite(STDOUT, "poll: vote=ok\n");
    }

    $channelModel = Channel::query()->findOrFail($channel->id->value);

    if (in_array('chatom.attachments', $packages, true)) {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $attachment = $app->make(AttachmentService::class)->upload($channelModel, smokeUpload('pixel.png', 'image/png', (string) $png), actor: $actor);
        smokeCheck($attachment->exists && $attachment->type === MediaKind::Image, 'the image upload was not stored as an image attachment');
        fwrite(STDOUT, "attachments: upload=ok type=image\n");
    }

    if (in_array('chatom.voice-message', $packages, true)) {
        $clip = $app->make(AttachmentService::class)->upload($channelModel, smokeUpload('clip.wav', 'audio/wav', smokeWav()), actor: $actor);
        $meta = is_array($clip->meta) ? $clip->meta : [];
        smokeCheck($clip->type === MediaKind::Voice && ($meta['duration_ms'] ?? null) === FakeMediaProbe::DURATION_MS, 'the voice-message upload was not probed: '.json_encode($meta));
        fwrite(STDOUT, 'voice-message: upload=ok duration_ms='.FakeMediaProbe::DURATION_MS."\n");
    }

    if (in_array('chatom.forum', $packages, true)) {
        $http = $app->make(HttpKernel::class);
        $request = Request::create('/'.trim($prefix, '/').'/forum/topics', 'POST', server: [
            'HTTP_X_SMOKE_ACTOR' => 'owner', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['title' => 'Consumer smoke '.bin2hex(random_bytes(4)), 'body' => 'first post'], JSON_THROW_ON_ERROR));
        $response = $http->handle($request);
        smokeCheck($response->getStatusCode() === 201, 'forum create-topic answered '.$response->getStatusCode().': '.$response->getContent());
        $http->terminate($request, $response);
        fwrite(STDOUT, "forum: create-topic=201\n");
    }

    $doctorExit = Artisan::call('chatom:doctor', ['--json' => true]);
    $doctor = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $errors = array_values(array_filter($doctor['findings'] ?? [], static fn (array $finding): bool => ($finding['severity'] ?? null) === 'error'));
    smokeCheck($errors === [], 'chatom:doctor reports errors (exit '.$doctorExit.'): '.json_encode($errors));
    fwrite(STDOUT, "doctor: errors=0\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'smoke: failed '.$exception::class.': '.$exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
}
exit(0);
