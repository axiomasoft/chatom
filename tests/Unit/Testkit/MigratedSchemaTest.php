<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Support\Schema\MigratedSchema;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

it('keeps the process migration for the same schema and forgets it for another one or after a rollback', function (): void {
    $uuid = new CompiledSchema([], ['default' => new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, 'chatom')], []);
    $bigint = new CompiledSchema([], ['default' => new SchemaSpace('default', true, 'testing', '', IdStrategy::Bigint, 'chatom')], []);

    try {
        RefreshDatabaseState::$migrated = true;
        MigratedSchema::prepare($uuid, 'testing');
        RefreshDatabaseState::$migrated = true;
        MigratedSchema::prepare($uuid, 'testing');
        expect(RefreshDatabaseState::$migrated)->toBeTrue();

        MigratedSchema::prepare($bigint, 'testing');
        expect(RefreshDatabaseState::$migrated)->toBeFalse();

        RefreshDatabaseState::$migrated = true;
        MigratedSchema::prepare($bigint, 'other');
        expect(RefreshDatabaseState::$migrated)->toBeFalse();

        RefreshDatabaseState::$migrated = true;
        MigratedSchema::forget();
        expect(RefreshDatabaseState::$migrated)->toBeFalse();
        RefreshDatabaseState::$migrated = true;
        MigratedSchema::prepare($bigint, 'other');
        expect(RefreshDatabaseState::$migrated)->toBeFalse();
    } finally {
        // The real process migration is unknown after this test: let the next RefreshDatabase test migrate afresh.
        MigratedSchema::forget();
        RefreshDatabaseState::$migrated = false;
    }
});
