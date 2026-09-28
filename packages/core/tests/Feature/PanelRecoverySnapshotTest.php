<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Messages\Data\RecoveryRequest;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Internal\Pipeline\OperationContext;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Testkit\Internal\Services\IsolatedPanelDatabase;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

it('reads a registered non-default panel on its own connection and clears after revocation', function (): void {
    IsolatedPanelDatabase::register('a05_recovery');
    $panel = (new Panel)->id('audit')->connection('a05_recovery')->tablePrefix('audit_chat')
        ->features(['reactions' => false, 'pins' => false]);
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);
    (new PanelTablesBuilder)->createAll($panel);

    $actor = recoveryActor('11111111-1111-7111-8111-111111111111');
    $actorId = (string) $actor->getChatomId();
    $channelId = '22222222-2222-7222-8222-222222222222';
    $messageId = '33333333-3333-7333-8333-333333333333';
    $connection = DB::connection('a05_recovery');
    $connection->table($panel->table('channels'))->insert([
        'id' => $channelId,
        'panel' => 'audit',
        'type' => 'messaging',
        'created_by' => $actorId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $connection->table($panel->table('members'))->insert([
        'id' => '44444444-4444-7444-8444-444444444444',
        'channel_id' => $channelId,
        'user_id' => $actorId,
        'channel_role' => 'member',
        'joined_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $connection->table($panel->table('messages'))->insert([
        'id' => $messageId,
        'panel' => 'audit',
        'channel_id' => $channelId,
        'position' => 1,
        'position_source' => 'commit',
        'sender_id' => $actorId,
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'panel secret',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $context = new OperationContext(
        operationId: 'recovery.snapshot',
        panelId: 'audit',
        connection: 'a05_recovery',
        actor: $actor,
        channelId: $channelId,
        capabilities: [],
    );
    $request = new RecoveryRequest(channelId: $channelId);
    $snapshot = app(RecoveryService::class)->snapshot($context, $request);

    expect($snapshot['disposition'])->toBe('replace')
        ->and($snapshot['channel']['id'])->toBe($channelId)
        ->and($snapshot['messages'][0]['body'])->toBe('panel secret')
        ->and($snapshot['members'][0]['user_id'])->toBe($actorId);

    $resolver = new class($actor) implements UserResolver
    {
        public function __construct(private readonly Chatable $actor) {}

        public function resolveFromRequest(Request $request): ?Chatable
        {
            return $request->header('X-Chatom-Actor') === $this->actor->getChatomId() ? $this->actor : null;
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return (string) $id === (string) $this->actor->getChatomId() ? $this->actor : null;
        }
    };
    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
    $url = route('chatom.channels.recovery', ['channel' => $channelId]).'?panel=audit';
    $this->getJson($url, ['X-Chatom-Actor' => $actorId])->assertOk()
        ->assertJsonPath('disposition', 'replace')
        ->assertJsonPath('messages.0.body', 'panel secret');

    $connection->table($panel->table('members'))->where('user_id', $actorId)->update(['left_at' => now()]);
    $revoked = app(RecoveryService::class)->snapshot($context, $request);

    expect($revoked['disposition'])->toBe('clear')
        ->and($revoked['reason'])->toBe('not_member')
        ->and($revoked['messages'])->toBe([]);
    $this->getJson($url, ['X-Chatom-Actor' => $actorId])->assertOk()
        ->assertJsonPath('disposition', 'clear');
});
