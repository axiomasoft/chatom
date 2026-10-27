<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Diagnostics\Internal\Services\PushReadiness;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use Chatom\Tests\Fixtures\Api\PushFixture as F;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('qualifies configured default durable push only for the current process', function (): void {
    [$findings, $slice] = app(PushReadiness::class)->slice(app(SpaceDefinitions::class)->default(), true);
    expect($findings)->toBe([])->and($slice['configured_durable_ready'])->toBeTrue()->and($slice['driver_key'])->toBe('probe')
        ->and($slice['delivery_mode'])->toBe('durable')->and($slice['writer_fleet_verified'])->toBeFalse();
    $this->artisan('chatom:doctor', ['--require-durable-push' => true, '--json' => true])->assertSuccessful();
});

it('warns for ordinary legacy doctor and fails strict qualification without pretending fleet detection', function (): void {
    ChatomConfig::override(['chatom.push.delivery_mode' => 'legacy_after_commit']);
    $space = app(SpaceDefinitions::class)->default();
    [$normal, $slice] = app(PushReadiness::class)->slice($space);
    [$strict] = app(PushReadiness::class)->slice($space, true);
    expect($normal[0]->code)->toBe('DOC-PUSH-LEGACY')->and($normal[0]->severity)->toBe(Severity::Warning)
        ->and($strict[0]->severity)->toBe(Severity::Error)->and($slice['conformance_ready'])->toBeFalse();
    $this->artisan('chatom:doctor', ['--json' => true])->assertSuccessful();
    $this->artisan('chatom:doctor', ['--require-durable-push' => true, '--json' => true])->assertFailed();
});

it('reports null driver as disabled and rejects configured missing schema', function (): void {
    ChatomConfig::override(['chatom.drivers.push' => 'null']);
    [$none, $slice] = app(PushReadiness::class)->slice(app(SpaceDefinitions::class)->default(), true);
    expect($none)->toBe([])->and($slice['status'])->toBe('push_disabled')->and($slice['configured_durable_ready'])->toBeFalse();
    ChatomConfig::override(['chatom.drivers.push' => 'probe']);
    F::db()->getSchemaBuilder()->table('chatom_outbox_deliveries', static fn ($table) => $table->dropColumn('progress'));
    [$findings, $slice] = app(PushReadiness::class)->slice(app(SpaceDefinitions::class)->default(), true);
    expect($findings[0]->code)->toBe('DOC-PUSH-NOT-READY')->and($slice['conformance_ready'])->toBeFalse();
    $this->artisan('chatom:doctor', ['--require-durable-push' => true])->assertFailed();
});

it('rejects a declared transport whose runtime factory returns the wrong driver contract', function (): void {
    F::$invalid = true;
    [$findings, $slice] = app(PushReadiness::class)->slice(app(SpaceDefinitions::class)->default(), true);
    expect($findings[0]->code)->toBe('DOC-PUSH-NOT-READY')->and($slice['prerequisites']['driver_compatible'])->toBeFalse()
        ->and($slice['conformance_ready'])->toBeFalse();
    expect(fn () => F::send())->toThrow(StorageDriverUnavailableException::class);
    expect(F::rows()->count())->toBe(0)->and(F::$bulk)->toBe([]);
});
