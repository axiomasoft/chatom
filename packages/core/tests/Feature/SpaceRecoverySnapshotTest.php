<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\PackageTestCase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('reads a registered non-default space on its own connection and clears after revocation', function (): void {
    IsolatedSpaceDatabase::register('a05_recovery');
    $actor = recoveryActor('11111111-1111-7111-8111-111111111111');
    $actorId = (string) $actor->getChatomId();
    $resolver = new class($actor) implements ActorProvider
    {
        use ProvidesTestActorType;

        public function __construct(private readonly Actor $actor) {}

        public function fromRequest(Request $request): ?Actor
        {
            return $request->header('X-Chatom-Actor') === $this->actor->getChatomId() ? $this->actor : null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return (string) $id === (string) $this->actor->getChatomId() ? $this->actor : null;
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // A space on its own connection declares its models, so the HTTP visibility gate can load its channel.
    $space = (new Space)->id('audit')->connection('a05_recovery')->tablePrefix('audit_chat')
        ->features(['reactions' => false, 'pins' => false])
        ->models(['channel' => AuditRecoveryChannel::class, 'member' => AuditRecoveryMember::class]);
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default'));
    $registry = spaceRegistryFixture($registry, $space);
    $space = $registry->get($space->getId());
    app()->instance(SpaceRegistry::class, $registry);
    (new SchemaFixtures)->migrate($space);

    $channelId = '22222222-2222-7222-8222-222222222222';
    $messageId = '33333333-3333-7333-8333-333333333333';
    $connection = DB::connection('a05_recovery');
    $connection->table($space->table('channels'))->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $actorId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $connection->table($space->table('members'))->insert([
        'id' => '44444444-4444-7444-8444-444444444444',
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => 'member',
        'joined_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $connection->table($space->table('messages'))->insert([
        'id' => $messageId,
        'channel_id' => $channelId,
        'position' => 1,
        'position_source' => 'commit',
        'sender_type' => 'user', 'sender_id' => $actorId,
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'space secret',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $context = new OperationSnapshot(
        operationId: 'recovery.snapshot',
        spaceId: 'audit',
        connection: 'a05_recovery',
        actor: $actor,
        channelId: $channelId,
        capabilities: [],
    );
    $request = new RecoveryRequest(channelId: $channelId);
    $snapshot = app(RecoveryService::class)->snapshot($context, $request);

    expect($snapshot['disposition'])->toBe('replace')
        ->and($snapshot['channel']['id'])->toBe($channelId)
        ->and($snapshot['messages'][0]['body'])->toBe('space secret')
        ->and($snapshot['members'][0]['member']['id'])->toBe($actorId);

    $url = route('chatom.channels.recovery', ['channel' => $channelId]).'?space=audit';
    $this->getJson($url, ['X-Chatom-Actor' => $actorId])->assertOk()
        ->assertJsonPath('disposition', 'replace')
        ->assertJsonPath('messages.0.body', 'space secret');

    $connection->table($space->table('members'))->where('actor_id', $actorId)->update(['left_at' => now()]);
    $revoked = app(RecoveryService::class)->snapshot($context, $request);

    expect($revoked['disposition'])->toBe('clear')
        ->and($revoked['reason'])->toBe('not_member')
        ->and($revoked['messages'])->toBe([]);
    // The former member may no longer view the private channel: the reason is the one a missing channel gets.
    $this->getJson($url, ['X-Chatom-Actor' => $actorId])->assertOk()
        ->assertJsonPath('disposition', 'clear')
        ->assertJsonPath('reason', 'not_found');
});

class AuditRecoveryChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'audit';

    protected string $chatomEntity = 'channels';
}

class AuditRecoveryMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'audit';

    protected string $chatomEntity = 'members';
}
