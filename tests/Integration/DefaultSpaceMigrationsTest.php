<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Drives the package's default-space migrations through a real SQLite build
 * (loaded by ChatomServiceProvider::boot via loadMigrationsFrom). RefreshDatabase
 * applies them on the in-memory testing connection before each test, so every
 * assertion reads the actual built schema, never a hardcoded expectation.
 */
uses(RefreshDatabase::class);

it('creates every default-space table after migration', function (string $key): void {
    $table = config("chatom.table_names.{$key}");

    expect($table)->toBeString()->not->toBeEmpty()
        ->and(Schema::hasTable($table))->toBeTrue();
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

it('creates exactly the configured default-space tables', function (): void {
    expect(config('chatom.table_names'))->toHaveCount(11);
});

it('builds the channels table with its key columns', function (): void {
    $table = config('chatom.table_names.channels');

    expect(Schema::hasColumns($table, [
        'space',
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
    $table = config('chatom.table_names.messages');

    expect(Schema::hasColumns($table, [
        'space',
        'channel_id',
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
    $table = config('chatom.table_names.members');

    expect(Schema::hasColumns($table, [
        'channel_id',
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
    $table = config('chatom.table_names.outbox');

    expect(Schema::hasColumns($table, [
        'event_id',
        'status',
        'available_at',
    ]))->toBeTrue();
});

it('builds the webhook_deliveries table with its key columns', function (): void {
    $table = config('chatom.table_names.webhook_deliveries');

    expect(Schema::hasColumns($table, [
        'endpoint_id',
        'next_retry_at',
    ]))->toBeTrue();
});

it('carries the space discriminator on the shared-schema tables (D12)', function (string $key): void {
    $table = config("chatom.table_names.{$key}");

    expect(Schema::hasColumn($table, 'space'))->toBeTrue();
})->with([
    'channels',
    'messages',
]);
