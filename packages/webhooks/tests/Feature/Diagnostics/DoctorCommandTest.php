<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function doctorOpsActor(string $id = '33333333-3333-7333-8333-333333333333'): Actor
{
    return new class($id) implements Actor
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
        ->and($payload['space'])->toBe('default')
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
    app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', (string) doctorOpsActor()->getChatomId()),
        name: 'Ops',
        memberIds: [],
    ));

    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://user:leaked-pass@hooks.example/path',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_EkdrAhn+udDaiTAUONIYkj/Fo+dMTfpr0l4AV5ewFRI=',
        'is_active' => true,
    ]);

    expect(Artisan::call('chatom:doctor'))->toBe(0);

    $text = Artisan::output();

    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(0);

    $json = Artisan::output();

    expect($text)->toContain('chatom doctor space=default')
        ->and($json)->toContain('"DOC-CONFIG"')
        ->and($json.$text)->not->toContain('whsec_EkdrAhn+udDaiTAUONIYkj/Fo+dMTfpr0l4AV5ewFRI=')
        ->and($json.$text)->not->toContain('leaked-pass')
        ->and($json.$text)->not->toContain('user:leaked-pass');
});

it('rejects an invalid lease during compilation before worker diagnostics', function (): void {
    ChatomConfig::set('chatom-webhooks.timeout', 10);
    ChatomConfig::set('chatom-webhooks.lease_seconds', 5);
    expect(fn () => Artisan::call('chatom:doctor', ['--format' => 'json']))
        ->toThrow(InvalidConfigurationException::class,
            'chatom-webhooks.lease_seconds: must be greater than timeout');
});

it('reports a missing space connection in JSON without crashing the remaining diagnostics', function (): void {
    spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('broken')->connection('not_declared'));

    expect(Artisan::call('chatom:doctor', ['--space' => 'broken', '--format' => 'json']))->toBe(1);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['ok'])->toBeFalse()
        ->and(array_column($payload['findings'], 'code'))->toContain('DOC-CONNECT-001')
        ->and($payload['slices']['DOC-SCHEMA']['status'])->toBe('skipped_connection_failed')
        ->and($payload['slices']['DOC-WORKER'])->toHaveKey('timeout');
});

it('detects member_count drift without printing row ids', function (): void {
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', (string) doctorOpsActor('44444444-4444-7444-8444-444444444444')->getChatomId()),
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
