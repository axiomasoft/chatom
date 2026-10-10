<?php

declare(strict_types=1);

use Acme\Badge\BadgeCodec;
use Acme\Badge\BadgeNode;
use Acme\Badge\GrowingUpgrader;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../../Fixtures/Documents/BadgeV2Node.php';

/**
 * chatom:nodes:upgrade (§Ex-7): eager upgrade of stored nodes of older versions, with an optimistic
 * `UPDATE … WHERE id = ? AND revision = ?`.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            return null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return upgradeActor($id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

function upgradeActor(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Author';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * Store `$count` messages carrying a version 1 badge (the registered definition is version 1 while they are
 * stored), then register the current version 2.
 *
 * @param  list<string>  $titles
 * @return list<Message>
 */
function storeBadgeV1Messages(array $titles): array
{
    $sender = upgradeActor();
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('acme.badge')));
    $messages = [];

    foreach ($titles as $index => $title) {
        $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [BadgeNode::node(1, "badge-{$index}", $title)]);
        $messages[] = app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $sender, body: '', content: $document))->fresh();
    }
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(BadgeNode::definition()));

    return $messages;
}

/** @return array{int, string} exit code and the command output */
function upgradeNodes(array $options = []): array
{
    $code = Artisan::call('chatom:nodes:upgrade', ['--node' => 'acme.badge', ...$options]);

    return [$code, trim(Artisan::output())];
}

/** @return list<array<string, mixed>> the stored badge attrs of every message, in creation order */
function storedBadges(): array
{
    return Message::query()->orderBy('position')->get()->map(static fn (Message $message): array => $message->getAttribute('content')['content'][0]['attrs'])->all();
}

it('counts what it would upgrade on --dry-run and writes nothing', function (): void {
    storeBadgeV1Messages(['Gold', 'Silver', 'Bronze']);
    $before = Message::query()->orderBy('position')->get()->map->getAttributes()->all();

    [$code, $output] = upgradeNodes(['--dry-run' => true]);

    expect($code)->toBe(0)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=3 upgraded=3 conflicts=0 invalid=0')
        ->and(Message::query()->orderBy('position')->get()->map->getAttributes()->all())->toBe($before)
        ->and(array_column(storedBadges(), 'version'))->toBe([1, 1, 1]);
});

it('upgrades every stored node of an older version to the current version', function (): void {
    storeBadgeV1Messages(['Gold', 'Silver', 'Bronze']);

    [$code, $output] = upgradeNodes();

    expect($code)->toBe(0)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=3 upgraded=3 conflicts=0 invalid=0')
        ->and(array_column(storedBadges(), 'version'))->toBe([2, 2, 2])
        ->and(array_column(array_column(storedBadges(), 'data'), 'title'))->toBe(['Gold', 'Silver', 'Bronze'])
        // A second run finds nothing left to upgrade.
        ->and(upgradeNodes()[1])->toBe('chatom:nodes:upgrade node=acme.badge scanned=0 upgraded=0 conflicts=0 invalid=0');
});

it('leaves the revision, body and update time of an upgraded message alone', function (): void {
    [$message] = storeBadgeV1Messages(['Gold']);

    upgradeNodes();
    $after = $message->fresh();

    expect($after->revision)->toBe($message->revision)
        ->and($after->body)->toBe($message->body)
        ->and($after->updated_at->equalTo($message->updated_at))->toBeTrue();
});

it('counts a conflict and skips the message when its revision changed under the scan', function (): void {
    storeBadgeV1Messages(['Gold', 'Silver', 'Bronze']);
    $class = app(SpaceDefinitions::class)->default()->model('message');
    $raced = false;
    Event::listen('eloquent.retrieved: '.$class, function (Message $message) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            // Another writer edits this message between the scan and the update.
            DB::table($message->getTable())->where($message->getKeyName(), $message->getKey())->update(['revision' => $message->revision + 1]);
        }
    });

    [$code, $output] = upgradeNodes();

    expect($code)->toBe(0)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=3 upgraded=2 conflicts=1 invalid=0')
        ->and(array_count_values(array_column(storedBadges(), 'version')))->toEqual([2 => 2, 1 => 1]);
});

it('leaves a message untouched, counts it invalid and exits 1 when the upgraded data does not decode', function (): void {
    storeBadgeV1Messages(['Gold', str_repeat('x', 41)]);

    [$code, $output] = upgradeNodes();

    expect($code)->toBe(1)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=2 upgraded=1 conflicts=0 invalid=1')
        ->and(array_column(storedBadges(), 'version'))->toBe([2, 1])
        ->and(storedBadges()[1]['data'])->toBe(['label' => str_repeat('x', 41)]);
});

it('leaves a message untouched and counts it invalid when the upgraded document exceeds the content size bound', function (): void {
    storeBadgeV1Messages(['Gold']);
    ChatomConfig::set('chatom.messages.max_content_bytes', 700);
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('acme.badge')->version(2)->codec(BadgeCodec::class)->upgraders(GrowingUpgrader::class)));

    [$code, $output] = upgradeNodes();

    expect($code)->toBe(1)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=1 upgraded=0 conflicts=0 invalid=1')
        ->and(array_column(storedBadges(), 'version'))->toBe([1]);
});

it('upgrades every node that has an upgrade chain when no --node is given', function (): void {
    storeBadgeV1Messages(['Gold']);

    $code = Artisan::call('chatom:nodes:upgrade');

    expect($code)->toBe(0)
        ->and(trim(Artisan::output()))->toBe('chatom:nodes:upgrade node=acme.badge scanned=1 upgraded=1 conflicts=0 invalid=0')
        ->and(array_column(storedBadges(), 'version'))->toBe([2]);
});

it('refuses a node that is not registered and a space that is not defined', function (): void {
    expect(Artisan::call('chatom:nodes:upgrade', ['--node' => 'acme.nope']))->toBe(1)
        ->and(Artisan::output())->toContain('Node [acme.nope] is not registered.')
        ->and(Artisan::call('chatom:nodes:upgrade', ['--space' => ['ghost']]))->toBe(1)
        ->and(Artisan::output())->toContain('Space [ghost] is not defined.')
        ->and(Artisan::call('chatom:nodes:upgrade', ['--chunk' => '0']))->toBe(1)
        ->and(Artisan::output())->toContain('The --chunk option must be an integer from 1 to 1000.');
});

it('reads in chunks and still upgrades every message', function (): void {
    storeBadgeV1Messages(['Gold', 'Silver', 'Bronze']);

    [$code, $output] = upgradeNodes(['--chunk' => '1']);

    expect($code)->toBe(0)
        ->and($output)->toBe('chatom:nodes:upgrade node=acme.badge scanned=3 upgraded=3 conflicts=0 invalid=0')
        ->and(array_column(storedBadges(), 'version'))->toBe([2, 2, 2]);
});
