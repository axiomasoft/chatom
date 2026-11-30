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

    /** @var AgentReplyPruner $pruner */
    $pruner = app(AgentReplyPruner::class);
    $result = $pruner->prune(now()->subDays(7), batchSize: 2);

    expect($result)->toBeInstanceOf(AgentReplyPruneResult::class)
        ->and($result->slots)->toBe(3)
        ->and($result->changes)->toBe(3)
        ->and(DB::table('chatom_agent_reply_slots')->pluck('id')->all())->toBe([$activeSlotId])
        ->and(DB::table('chatom_agent_reply_changes')->pluck('slot_id')->all())->toBe([$activeSlotId]);

    // Also verify chatom:prune --days=1 deletes the remaining slot+change cleanly.
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();

    expect(DB::table('chatom_agent_reply_slots')->count())->toBe(0)
        ->and(DB::table('chatom_agent_reply_changes')->count())->toBe(0);
});
