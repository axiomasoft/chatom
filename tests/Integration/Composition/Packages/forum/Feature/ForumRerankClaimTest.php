<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

it('discovers bounded duplicate candidates without locks and processes an oversized chunk in bounded transactions', function (): void {
    $channels = [];
    $topics = [];
    for ($n = 0; $n < 501; $n++) {
        $id = (string) Str::uuid();
        $channels[] = ['id' => $id, 'type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner', 'created_at' => now(), 'updated_at' => now()];
        $topics[] = ['channel_id' => $id, 'slug' => 'bounded-'.$n, 'needs_rerank' => true, 'created_at' => now(), 'updated_at' => now()];
    }
    ForumChannel::query()->insert($channels);
    ForumTopic::query()->insert($topics);
    $reads = app(ForumRankingReadRepository::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $first = $reads->candidateChannels(1000);
    $second = $reads->candidateChannels(1000);
    expect($first)->toHaveCount(500)->toEqual($second);
    foreach (DB::getQueryLog() as $query) {
        expect(strtolower($query['query']))->not->toContain('for update')->not->toContain('for share');
    }
    DB::disableQueryLog();
    expect(Artisan::call('chatom:forum:rerank', ['--chunk' => 1000]))->toBe(0)
        ->and(Artisan::output())->toContain('Reranked 501 forum topic(s)')
        ->and(ForumTopic::query()->where('needs_rerank', true)->count())->toBe(0)
        ->and(ForumTopic::query()->whereNull('score_updated_at')->count())->toBe(0);
});
