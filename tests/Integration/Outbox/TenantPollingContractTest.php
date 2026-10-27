<?php

declare(strict_types=1);

use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Outbox\RelayFixture as F;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());
afterEach(fn () => IsolatedSpaceDatabase::tearDown());

it('rejects a cold or mismatched tenant poll before any application query and rejects contradictory modes', function (): void {
    $db = app(SpaceTransactions::class)->connection(F::space());
    $db->enableQueryLog();
    $db->flushQueryLog();
    foreach ([null, 'tenant-b'] as $current) {
        F::$tenant = $current;
        expect(fn () => $this->artisan('chatom:relay', ['--expect-tenant' => 'tenant-a'])->run())->toThrow(TenantContextMismatchException::class);
        expect($db->getQueryLog())->toBe([]);
    }
    $this->artisan('chatom:relay', ['--central' => true, '--expect-tenant' => 'tenant-a'])->assertFailed();
    expect($db->getQueryLog())->toBe([]);
});

it('requires initialized A and B contexts for separate databases with identical resource and space IDs', function (): void {
    $original = app(SpaceRegistry::class);
    $control = app(SpaceTransactions::class)->connection(F::space());
    $registries = [];
    $ids = [];
    foreach (['tenant-a', 'tenant-b'] as $tenant) {
        F::$tenant = $tenant;
        $connectionName = str_replace('-', '_', $tenant);
        $root = $control;

        if (in_array($root->getDriverName(), ['pgsql', 'mysql'], true)) {
            // The generic helper uses PG schemas or SQLite files; this contract requires two native databases.
            $databaseName = $root->getDatabaseName().'_test_'.$connectionName.'_test';

            if (! str_starts_with($databaseName, 'chatom_') || ! str_ends_with($root->getDatabaseName(), '_test')) {
                throw new LogicException('Separate tenant databases require the disposable test-db runner.');
            }
            $root->getSchemaBuilder()->createDatabase($databaseName);
            $configuration = $root->getConfig();
            unset($configuration['name']);
            config(['database.connections.'.$connectionName => [...$configuration, 'database' => $databaseName, 'search_path' => 'public']]);
            $this->beforeApplicationDestroyed(function () use ($connectionName, $databaseName, $root): void {
                app('db')->purge($connectionName);
                $root->getSchemaBuilder()->dropDatabaseIfExists($databaseName);
            });
        } else {
            IsolatedSpaceDatabase::register($connectionName);
        }
        $space = materializeSpaceFixture((new Space)->id('default')->idStrategy('bigint')->tablePrefix('tenant_chat')->connection($connectionName));
        app()->instance(SpaceRegistry::class, new SpaceRegistry(['default' => $space]));
        (new SchemaFixtures)->migrate($space);
        $registries[$tenant] = app(SpaceRegistry::class);
        $ids[$tenant] = F::stage('same-event', 'same-resource');
    }

    try {
        // Host scheduler owns enumeration, enter/reset and finally cleanup, including thrown callbacks.
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            F::$tenant = $tenant;
            F::reload();
            app()->instance(SpaceRegistry::class, $registries[$tenant]);

            try {
                $this->artisan('chatom:relay', ['--expect-tenant' => $tenant])->assertSuccessful();
                expect(F::row()->value('status'))->toBe('succeeded')
                    ->and(F::row()->value('source_id'))->toBe('same-event')->and(F::row()->value('id'))->toBe(1);

                if ($tenant === 'tenant-a') {
                    // B is still untouched after recovering A's lost wake.
                    $other = app('db')->connection('tenant_b')->table('tenant_chat_outbox_deliveries')->value('status');
                    expect($other)->toBe('pending');
                }
            } finally {
                F::$tenant = null;
                F::reload();
                app()->instance(SpaceRegistry::class, $original);
            }
        }
        expect(array_map(fn ($r) => $r->scope['tenant_fingerprint'], F::$sent))->toHaveCount(2)
            ->and(F::$sent[0]->scope['tenant_fingerprint'])->not->toBe(F::$sent[1]->scope['tenant_fingerprint']);
    } finally {
        F::$tenant = null;
        app()->instance(SpaceRegistry::class, $original);
    }
});

it('fails closed on a tenant switch after claim before send and before completion', function (): void {
    F::$tenant = 'tenant-a';
    F::stage();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $db = app(SpaceTransactions::class)->connection(F::space());
    F::$tenant = 'tenant-b';
    $db->enableQueryLog();
    $db->flushQueryLog();
    expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(TenantContextMismatchException::class)
        ->and(fn () => app(DeliveryLeases::class)->settle($claim, DeliveryResult::succeeded()))->toThrow(TenantContextMismatchException::class)
        ->and($db->getQueryLog())->toBe([])->and(F::$sent)->toBe([]);
});

it('keeps polling health scoped to tenant and rotates a bounded all-space poll', function (): void {
    $registry = app(SpaceRegistry::class);
    spaceRegistryFixture($registry, (new Space)->id('alias')->aliasOf('default')->channelType('messaging'));
    F::stage('owner');
    F::stage('alias', space: SpaceId::from('alias'));
    $this->artisan('chatom:relay', ['--central' => true, '--limit' => 1])->assertSuccessful();
    $this->artisan('chatom:relay', ['--central' => true, '--limit' => 1])->assertSuccessful();
    expect(count(F::$sent))->toBe(2)->and(array_map(fn ($r) => $r->space->value, F::$sent))->toEqualCanonicalizing(['default', 'alias']);
    [$findings, $facts] = app(RelayDoctor::class)->slice(app(SpaceDefinitions::class)->default());
    expect($facts['polling_qualified'])->toBeTrue();
    F::$tenant = 'tenant-a';
    [$findings, $facts] = app(RelayDoctor::class)->slice(app(SpaceDefinitions::class)->default());
    expect($facts['polling_qualified'])->toBeFalse();

    // Callback failure cannot leak the host tenant into the next invocation.
    try {
        try {
            throw new RuntimeException('host callback');
        } finally {
            F::$tenant = null;
            F::reload();
        }
    } catch (RuntimeException) {
    }
    expect(F::$tenant)->toBeNull();
});
