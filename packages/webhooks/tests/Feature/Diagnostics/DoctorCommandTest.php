<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Webhooks\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function doctorOpsActor(string $id = '33333333-3333-7333-8333-333333333333'): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(
            private readonly string $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Doctor';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('emits stable JSON slices with zero writes', function (): void {
    $writes = [];

    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['ok'])->toBeTrue()
        ->and($payload['panel'])->toBe('default')
        ->and($payload['slices'])->toHaveKeys([
            'DOC-CONFIG',
            'DOC-CONNECT',
            'DOC-SCHEMA',
            'DOC-INDEX',
            'DOC-BACKLOG',
            'DOC-DRIFT',
            'DOC-WORKER',
        ])
        ->and($payload['slices']['DOC-DRIFT']['status'])->toBe('ok')
        ->and($writes)->toBeEmpty();
});

it('prints human output and redacts seeded secrets', function (): void {
    app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: (string) doctorOpsActor()->getChatomId(),
        name: 'Ops',
        memberIds: [],
    ));

    WebhookEndpoint::query()->create([
        'url' => 'https://user:leaked-pass@hooks.example/path',
        'events' => ['message.created'],
        'signing_secret' => 'seeded-signing-secret-xyz',
        'is_active' => true,
    ]);

    expect(Artisan::call('chatom:doctor'))->toBe(0);

    $text = Artisan::output();

    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(0);

    $json = Artisan::output();

    expect($text)->toContain('chatom doctor panel=default')
        ->and($json)->toContain('"DOC-CONFIG"')
        ->and($json.$text)->not->toContain('seeded-signing-secret-xyz')
        ->and($json.$text)->not->toContain('leaked-pass')
        ->and($json.$text)->not->toContain('user:leaked-pass');
});

it('flags a lease that does not outlive timeout', function (): void {
    config()->set('chatom-webhooks.timeout', 10);
    config()->set('chatom-webhooks.lease_seconds', 5);

    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(1);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $codes = array_column($payload['findings'], 'code');

    expect($payload['ok'])->toBeFalse()
        ->and($codes)->toContain('DOC-WORKER-001');
});

it('reports a missing panel connection in JSON without crashing the remaining diagnostics', function (): void {
    app(PanelRegistry::class)->register((new Panel)->id('broken')->connection('not_declared'));

    expect(Artisan::call('chatom:doctor', ['--panel' => 'broken', '--format' => 'json']))->toBe(1);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['ok'])->toBeFalse()
        ->and(array_column($payload['findings'], 'code'))->toContain('DOC-CONNECT-001')
        ->and($payload['slices']['DOC-SCHEMA']['status'])->toBe('skipped_connection_failed')
        ->and($payload['slices']['DOC-WORKER'])->toHaveKey('timeout');
});

it('detects member_count drift without printing row ids', function (): void {
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: (string) doctorOpsActor('44444444-4444-7444-8444-444444444444')->getChatomId(),
        memberIds: [],
    ));

    Channel::query()->whereKey($channel->getKey())->update(['member_count' => 99]);

    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $codes = array_column($payload['findings'], 'code');

    expect($codes)->toContain('DOC-DRIFT-001')
        ->and($payload['slices']['DOC-DRIFT']['status'])->toBe('drift')
        ->and(json_encode($payload))->not->toContain((string) $channel->getKey());
});
