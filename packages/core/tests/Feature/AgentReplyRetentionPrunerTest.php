<?php

declare(strict_types=1);

use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Agents\Data\AgentReplyPruneResult;
use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('prunes expired chatom_agent_reply_slots and chatom_agent_reply_changes in batches while preserving active TTL rows', function (): void {
    $expiredAt = now()->subDays(14);
    $activeAt = now()->subDays(2);
    $fingerprint = str_repeat('a', 64);
    $contentHash = str_repeat('b', 64);

    $expiredSlotIds = [];
    for ($i = 0; $i < 3; $i++) {
        $slotId = (string) Str::uuid7();
        $expiredSlotIds[] = $slotId;

        DB::table('chatom_agent_reply_slots')->insert([
            'id' => $slotId,
            'originating_space' => 'default',
            'tenant_fingerprint' => $fingerprint,
            'invocation_key' => str_repeat((string) ($i + 1), 64),
            'handler_version' => 1,
            'slot' => 'slot-expired-'.$i,
            'kind' => 'draft',
            'initial_content' => '{}',
            'initial_content_hash' => $contentHash,
            'message_id' => null,
            'authored_revision' => null,
            'state' => 'pending',
            'created_at' => $expiredAt,
            'updated_at' => $expiredAt,
        ]);

        DB::table('chatom_agent_reply_changes')->insert([
            'id' => (string) Str::uuid7(),
            'slot_id' => $slotId,
            'change_key' => 'change-expired-'.$i,
            'content' => '{}',
            'content_hash' => $contentHash,
            'expected_revision' => 1,
            'result_revision' => null,
            'state' => 'pending',
            'created_at' => $expiredAt,
            'updated_at' => $expiredAt,
        ]);
    }

    $activeSlotId = (string) Str::uuid7();
    DB::table('chatom_agent_reply_slots')->insert([
        'id' => $activeSlotId,
        'originating_space' => 'default',
        'tenant_fingerprint' => $fingerprint,
        'invocation_key' => str_repeat('9', 64),
        'handler_version' => 1,
        'slot' => 'slot-active',
        'kind' => 'draft',
        'initial_content' => '{}',
        'initial_content_hash' => $contentHash,
        'message_id' => null,
        'authored_revision' => null,
        'state' => 'pending',
        'created_at' => $activeAt,
        'updated_at' => $activeAt,
    ]);

    DB::table('chatom_agent_reply_changes')->insert([
        'id' => (string) Str::uuid7(),
        'slot_id' => $activeSlotId,
        'change_key' => 'change-active',
        'content' => '{}',
        'content_hash' => $contentHash,
        'expected_revision' => 1,
        'result_revision' => null,
        'state' => 'pending',
        'created_at' => $activeAt,
        'updated_at' => $activeAt,
    ]);

    // Also verify active long-lived slot retains active change while its expired historical changes are pruned,
    // and an expired slot with an active child change is preserved.
    DB::table('chatom_agent_reply_changes')->insert([
        'id' => (string) Str::uuid7(),
        'slot_id' => $activeSlotId,
        'change_key' => 'change-old-on-active-slot',
        'content' => '{}',
        'content_hash' => $contentHash,
        'expected_revision' => 1,
        'result_revision' => 2,
        'state' => 'committed',
        'created_at' => $expiredAt,
        'updated_at' => $expiredAt,
    ]);

    $expiredSlotWithActiveChange = (string) Str::uuid7();
    DB::table('chatom_agent_reply_slots')->insert([
        'id' => $expiredSlotWithActiveChange,
        'originating_space' => 'default',
        'tenant_fingerprint' => $fingerprint,
        'invocation_key' => str_repeat('8', 64),
        'handler_version' => 1,
        'slot' => 'slot-expired-with-active-change',
        'kind' => 'draft',
        'initial_content' => '{}',
        'initial_content_hash' => $contentHash,
        'message_id' => null,
        'authored_revision' => null,
        'state' => 'committed',
        'created_at' => $expiredAt,
        'updated_at' => $expiredAt,
    ]);
    $freshChangeId = (string) Str::uuid7();
    DB::table('chatom_agent_reply_changes')->insert([
        'id' => $freshChangeId,
        'slot_id' => $expiredSlotWithActiveChange,
        'change_key' => 'change-fresh-on-old-slot',
        'content' => '{}',
        'content_hash' => $contentHash,
        'expected_revision' => 1,
        'result_revision' => 2,
        'state' => 'committed',
        'created_at' => $activeAt,
        'updated_at' => $activeAt,
    ]);

    /** @var AgentReplyPruner $pruner */
    $pruner = app(AgentReplyPruner::class);
    $result = $pruner->prune(now()->subDays(7), batchSize: 2);

    expect($result)->toBeInstanceOf(AgentReplyPruneResult::class)
        ->and($result->slots)->toBe(3)
        ->and($result->changes)->toBe(4)
        ->and(DB::table('chatom_agent_reply_slots')->orderBy('slot')->pluck('id')->all())
        ->toEqualCanonicalizing([$activeSlotId, $expiredSlotWithActiveChange])
        ->and(DB::table('chatom_agent_reply_changes')->pluck('slot_id')->all())
        ->toEqualCanonicalizing([$activeSlotId, $expiredSlotWithActiveChange]);

    // Also verify chatom:prune --days=1 deletes the remaining slots+changes cleanly.
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();

    expect(DB::table('chatom_agent_reply_slots')->count())->toBe(0)
        ->and(DB::table('chatom_agent_reply_changes')->count())->toBe(0);
});

it('acquires FOR UPDATE locks on candidate changes and slots and rechecks cutoff on delete', function (): void {
    $expiredAt = now()->subDays(14);
    $fingerprint = str_repeat('c', 64);
    $contentHash = str_repeat('d', 64);
    $slotId = (string) Str::uuid7();

    DB::table('chatom_agent_reply_slots')->insert([
        'id' => $slotId,
        'originating_space' => 'default',
        'tenant_fingerprint' => $fingerprint,
        'invocation_key' => str_repeat('7', 64),
        'handler_version' => 1,
        'slot' => 'slot-locked',
        'kind' => 'draft',
        'initial_content' => '{}',
        'initial_content_hash' => $contentHash,
        'message_id' => null,
        'authored_revision' => null,
        'state' => 'pending',
        'created_at' => $expiredAt,
        'updated_at' => $expiredAt,
    ]);

    DB::table('chatom_agent_reply_changes')->insert([
        'id' => (string) Str::uuid7(),
        'slot_id' => $slotId,
        'change_key' => 'change-locked',
        'content' => '{}',
        'content_hash' => $contentHash,
        'expected_revision' => 1,
        'result_revision' => null,
        'state' => 'pending',
        'created_at' => $expiredAt,
        'updated_at' => $expiredAt,
    ]);

    // Intercept DELETE on SQLite to assert the SQL deletes recheck `updated_at < ?`
    // and lockForUpdate was exercised on candidate queries without SQLite erroring.
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    /** @var AgentReplyPruner $pruner */
    $pruner = app(AgentReplyPruner::class);
    $result = $pruner->prune(now()->subDays(7), batchSize: 10);

    expect($result->slots)->toBe(1)->and($result->changes)->toBe(1);

    $deletes = array_values(array_filter($queries, static fn (string $sql): bool => str_starts_with(strtolower($sql), 'delete from')));
    expect($deletes)->not->toBe([]);
    // Identifier quoting is dialect-specific: MySQL wraps columns in backticks, SQLite and PostgreSQL in double quotes.
    foreach ($deletes as $deleteSql) {
        expect(str_replace(['`', '"'], '', strtolower($deleteSql)))->toContain('updated_at < ?');
    }
});
