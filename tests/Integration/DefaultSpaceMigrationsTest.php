<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Drives the default space's schema steps through a real SQLite build (the step migrations the package loads).
 * RefreshDatabase applies them on the in-memory testing connection before each test, so every assertion reads the
 * actual built schema, never a hardcoded expectation. The expected table names come from the compiled schema.
 */
uses(RefreshDatabase::class);

function defaultSpaceTable(string $logical): string
{
    return app(CompiledSchema::class)->space('default')->table($logical);
}

it('creates every default-space table after migration', function (string $logical): void {
    $table = defaultSpaceTable($logical);

    expect($table)->toBe("chatom_{$logical}")->and(Schema::hasTable($table))->toBeTrue();
})->with([
    'channels',
    'members',
    'messages',
    'reactions',
    'attachments',
    'pins',
    'mentions',
    'receipts',
    'outbox',
    'webhook_endpoints',
    'webhook_deliveries',
]);

it('builds the channels table with its key columns', function (): void {
    expect(Schema::hasColumns(defaultSpaceTable('channels'), [
        'type',
        'frozen',
        'revision',
        'extra_data',
        'last_message_id',
        'last_message_at',
        'member_count',
        'archived_at',
    ]))->toBeTrue();
});

it('builds the messages table with its key columns', function (): void {
    expect(Schema::hasColumns(defaultSpaceTable('messages'), [
        'channel_id',
        'sender_type',
        'sender_id',
        'type',
        'status',
        'silent',
        'reply_to_id',
        'parent_id',
        'thread_root_id',
        'reply_count',
        'quoted_message_id',
        'client_message_id',
        'reaction_summary',
        'extra_data',
        'deleted_at',
    ]))->toBeTrue();
});

it('builds the members table with its key columns', function (): void {
    expect(Schema::hasColumns(defaultSpaceTable('members'), [
        'channel_id',
        'user_type',
        'user_id',
        'channel_role',
        'revision',
        'left_at',
        'last_read_message_id',
        'unread_count',
        'notifications',
    ]))->toBeTrue();
});

it('builds the outbox table with its key columns', function (): void {
    expect(Schema::hasColumns(defaultSpaceTable('outbox'), [
        'event_id',
        'status',
        'available_at',
    ]))->toBeTrue();
});

it('builds the webhook_deliveries table with its key columns', function (): void {
    expect(Schema::hasColumns(defaultSpaceTable('webhook_deliveries'), [
        'endpoint_id',
        'next_retry_at',
    ]))->toBeTrue();
});

it('keeps no space discriminator column on the channel and message tables (isolation is the physical table)', function (string $logical): void {
    expect(Schema::hasColumn(defaultSpaceTable($logical), 'space'))->toBeFalse();
})->with([
    'channels',
    'messages',
]);
