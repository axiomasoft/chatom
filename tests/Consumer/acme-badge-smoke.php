<?php

declare(strict_types=1);

use Acme\ChatomBadge\Events\BadgeAwarded;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

require __DIR__.'/vendor/autoload.php';

final readonly class BadgeSmokeActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Badge smoke';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class BadgeSmokeActors implements ActorProvider
{
    public function type(): string
    {
        return 'badge_smoke';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): Actor => new BadgeSmokeActor($id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof BadgeSmokeActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Badge-Actor');

        return is_string($id) ? new BadgeSmokeActor($id) : null;
    }
}

function badgeCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function badgeCommand(string $command, array $options = []): string
{
    $code = Artisan::call($command, $options);
    $output = trim(Artisan::output());
    badgeCheck($code === 0, $command.' failed: '.$output);

    return $output;
}

try {
    foreach (['axiomasoft/chatom', 'acme/chatom-badge'] as $package) {
        badgeCheck(! is_link(InstalledVersions::getInstallPath($package)), 'Consumer must use copied path packages: '.$package);
    }
    $app = require __DIR__.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    ChatomConfig::set('chatom.actors.providers', [BadgeSmokeActors::class]);
    echo badgeCommand('chatom:schema:sync')."\n";
    badgeCommand('migrate', ['--force' => true, '--no-interaction' => true]);
    badgeCommand('chatom:schema:sync', ['--check' => true]);

    $space = $app->make(SpaceDefinitions::class)->default();
    $db = $app['db']->connection($space->connectionName());
    badgeCheck($db->getSchemaBuilder()->hasTable($space->table('badge_awards')), 'External schema was not migrated.');
    $seedV1 = in_array('--seed-v1', $argv, true);
    $doctorExit = Artisan::call('chatom:schema:doctor', ['--json' => true]);
    file_put_contents(__DIR__.'/acme-badge-doctor-exit.txt', $doctorExit."\n");
    $doctorJson = Artisan::output();
    file_put_contents(__DIR__.'/acme-badge-doctor.json', $doctorJson);
    $findings = json_decode($doctorJson, true, 512, JSON_THROW_ON_ERROR);
    $sqliteUnverified = ['column-definition-unverified', 'index-definition-unverified', 'foreign-key-definition-unverified', 'column-auto-increment'];
    $structural = array_filter($findings, static fn (array $row): bool => ! in_array($row['kind'], $sqliteUnverified, true));
    badgeCheck($structural === [], 'Schema doctor found structural drift: '.json_encode($structural));
    badgeCheck($doctorExit === ($findings === [] ? 0 : 1), 'Unexpected schema doctor exit.');
    echo 'chatom:schema:doctor structural-findings=0 unverified='.count($findings)."\n";

    $awarded = [];
    Event::listen(BadgeAwarded::class, static function (BadgeAwarded $event) use (&$awarded): void {
        $awarded[] = $event;
    });
    $actor = ActorRef::of('badge_smoke', 'owner');
    $document = MessageDocument::fromArray(['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'content' => [[
            'type' => 'extension', 'attrs' => ['ext' => 'acme.badge', 'instanceId' => 'badge-gold', 'version' => 1,
                'data' => ['label' => 'Gold'], 'fallbackText' => '[Gold badge]'],
        ]],
    ]]]);
    $messages = $app->make(Messages::class);

    if ($seedV1) {
        $channel = $app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $actor));
        $command = new SendMessage(channel: $channel->id, sender: $actor, content: $document, clientMessageId: 'badge-smoke-v1');
        $message = $messages->send($command)->message;
        badgeCheck($message->content->extensionNodes()[0]['version'] === 1, 'The v1 release must store a v1 envelope.');
        $messages->send($command);
        badgeCheck(count($awarded) === 1 && $awarded[0]->title === 'Gold', 'A replay emitted a duplicate award event.');
        file_put_contents(__DIR__.'/acme-badge-v1.json', json_encode(['message_id' => $message->id->value], JSON_THROW_ON_ERROR));
        echo "acme-badge: seed-v1 ok awards=1 replay-events=1\n";
        exit(0);
    }
    $seed = json_decode(file_get_contents(__DIR__.'/acme-badge-v1.json'), true, 512, JSON_THROW_ON_ERROR);
    $message = $messages->find(new FindMessage(MessageId::from($seed['message_id'])));
    badgeCheck($message->content->extensionNodes()[0]['version'] === 1, 'Upgrade seed must still be stored as v1.');
    $read = $messages->find(new FindMessage($message->id));
    badgeCheck($read->nodes[0]->version === 2 && $read->nodes[0]->data === ['title' => 'Gold'], 'Lazy upgrade did not produce v2.');
    badgeCheck($db->table($space->table('badge_awards'))->where('message_id', $message->id->value)->value('title') === 'Gold', 'Projection did not write its own child table.');
    echo badgeCommand('chatom:nodes:upgrade', ['--node' => 'acme.badge'])."\n";
    $stored = $messages->find(new FindMessage($message->id))->content->extensionNodes()[0];
    badgeCheck($stored['version'] === 2 && $stored['data'] === ['title' => 'Gold'], 'Eager upgrade did not rewrite the stored envelope.');

    $uri = '/api/v1/chatom/badges/'.$message->id->value;
    $http = $app->make(HttpKernel::class);
    foreach (['owner' => 200, 'outsider' => 403] as $viewer => $expected) {
        $request = Request::create($uri, 'GET', server: ['HTTP_X_BADGE_ACTOR' => $viewer, 'HTTP_ACCEPT' => 'application/json']);
        $response = $http->handle($request);
        badgeCheck($response->getStatusCode() === $expected, 'Badge route authorization failed for '.$viewer.': '.$response->getContent());

        if ($viewer === 'owner') {
            badgeCheck(json_decode($response->getContent(), true)['data'][0]['title'] === 'Gold', 'Badge route did not return projected data.');
        }
        $http->terminate($request, $response);
    }

    // P2 implementers of the installed plugin: contributed view field, acme search driver, repair scan.
    $request = Request::create('/api/v1/chatom/messages/'.$message->id->value, 'GET', server: ['HTTP_X_BADGE_ACTOR' => 'owner', 'HTTP_ACCEPT' => 'application/json']);
    $response = $http->handle($request);
    badgeCheck(($response->getStatusCode() === 200) && (json_decode($response->getContent(), true)['data']['acme_badges'] ?? null) === ['Gold'], 'Contributed acme_badges field missing: '.$response->getContent());
    $http->terminate($request, $response);
    ChatomConfig::set('chatom.drivers.search', 'acme');
    $found = $app->make(ChatManager::class)->searchDriver()->search(new SearchQuery($space->spaceId(), $message->channel->value, 'Gol'));
    badgeCheck($found->messageIds === [$message->id->value], 'The acme search driver did not find the badge.');
    $scan = json_decode(badgeCommand('chatom:repair', ['projection' => 'PRJ-ACME-BADGE-AWARDS', '--scan' => true, '--json' => true]), true, 512, JSON_THROW_ON_ERROR);
    badgeCheck($scan['ids'] === [$message->id->value] && $scan['drifted'] === 0, 'Repair scan of the acme projection failed: '.json_encode($scan));
    echo "acme-badge: implementers contributor=ok search=acme scan=1\n";

    $before = $db->table($space->table('messages'))->count();
    $empty = $document->toArray();
    $empty['content'][0]['content'][0]['attrs']['version'] = 2;
    $empty['content'][0]['content'][0]['attrs']['data'] = ['title' => '   '];

    try {
        $messages->send(new SendMessage(channel: $message->channel, sender: $actor, content: MessageDocument::fromArray($empty)));

        throw new RuntimeException('Empty badge was accepted.');
    } catch (MessageRejectedException $exception) {
        badgeCheck($exception->reason()->code() === 'acme.badge.empty', 'Wrong empty badge rejection reason.');
    }
    badgeCheck($db->table($space->table('messages'))->count() === $before && $awarded === [], 'Rejected badge or upgrade produced events.');

    ChatomConfig::set('chatom.plugins.disabled', ['acme.badge']);
    $opaque = $app->make(Messages::class)->find(new FindMessage($message->id))->nodes[0];
    badgeCheck($opaque->status === 'unknown' && $opaque->data === ['title' => 'Gold'] && $opaque->fallbackText === '[Gold badge]', 'Disabling the plugin lost its opaque data.');
    echo "acme-badge: ok lazy=v2 eager=v2 awards=1 replay-events=1 route=200/403 disabled=unknown\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'acme-badge: failed '.$exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
