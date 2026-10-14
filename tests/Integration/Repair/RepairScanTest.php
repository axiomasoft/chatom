<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * D7: `chatom:repair <projection> --scan` lists the ids a projection covers as one bounded, write-free page (keyset,
 * pinned to the high-water mark of the first page) with a manifest and digest; applying stays an explicit --id list
 * with that digest.
 */
uses(RefreshDatabase::class);

const SCAN_PROJECTION = 'PRJ-THREAD-ROOT';

/** @return array{channel: Channel, root: Message} */
function scanSeed(int $replies): array
{
    $channel = Channel::query()->create([
        'type' => 'team',
        'created_by_type' => 'user', 'created_by_id' => '7a1e0c2d-4b5f-7a60-8c91-d2e3f4a5b6c7',
    ]);
    $root = scanMessage($channel, 1);
    scanReplies($channel, $root, $replies, 2, now()->subHour());

    return ['channel' => $channel, 'root' => $root];
}

function scanMessage(Channel $channel, int $position, ?Message $parent = null): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '7a1e0c2d-4b5f-7a60-8c91-d2e3f4a5b6c7',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'message '.$position,
        'silent' => false,
        'position' => $position,
        'position_source' => PositionSource::Commit,
        'parent_id' => $parent?->getKey(),
    ]);
}

/** Bulk replies as a pre-roots install stored them: parent_id written, thread_root_id never. */
function scanReplies(Channel $channel, Message $root, int $count, int $firstPosition, Carbon $at): void
{
    if ($count === 0) {
        return;
    }

    $template = (array) DB::table('chatom_messages')->where('id', scanMessage($channel, $firstPosition + $count, $root)->getKey())->first();
    DB::table('chatom_messages')->where('id', $template['id'])->delete();
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $rows[] = array_replace($template, [
            'id' => (string) Str::uuid7($at->copy()->addMillis($i)),
            'position' => $firstPosition + $i,
            'body' => 'reply '.($firstPosition + $i),
            'thread_root_id' => null,
        ]);
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('chatom_messages')->insert($chunk);
    }
}

/** @return array<string, mixed> */
function scanRun(array $options): array
{
    $code = Artisan::call('chatom:repair', ['projection' => SCAN_PROJECTION, '--json' => true, ...$options]);

    return ['exit' => $code, 'manifest' => json_decode(Artisan::output(), true) ?? []];
}

it('pages 1200 replies by keyset: 500, 500, 200, no id twice, no id missed', function (): void {
    scanSeed(1200);

    $first = scanRun(['--scan' => true, '--limit' => 500]);
    $second = scanRun(['--scan' => true, '--limit' => 500, '--cursor' => $first['manifest']['extra']['scan']['next_cursor']]);
    $third = scanRun(['--scan' => true, '--limit' => 500, '--cursor' => $second['manifest']['extra']['scan']['next_cursor']]);

    expect([$first['exit'], $second['exit'], $third['exit']])->toBe([0, 0, 0])
        ->and([$first['manifest']['count'], $second['manifest']['count'], $third['manifest']['count']])->toBe([500, 500, 200])
        ->and($first['manifest']['extra']['scan']['next_cursor'])->toBeString()
        ->and($first['manifest']['extra']['scan']['high_water'])->toBeString()->not->toBe('')
        ->and($third['manifest']['extra']['scan']['next_cursor'])->toBeNull()
        ->and($second['manifest']['extra']['scan']['high_water'])->toBe($first['manifest']['extra']['scan']['high_water']);

    $all = [...$first['manifest']['ids'], ...$second['manifest']['ids'], ...$third['manifest']['ids']];
    $stored = DB::table('chatom_messages')->whereNotNull('parent_id')->orderBy('id')->pluck('id')->map(strval(...))->all();

    expect($all)->toBe($stored);
});

it('keeps rows inserted after the first page out of the scan', function (): void {
    ['channel' => $channel, 'root' => $root] = scanSeed(30);

    $first = scanRun(['--scan' => true, '--limit' => 20]);
    scanReplies($channel, $root, 5, 100, now()->addHour());
    $second = scanRun(['--scan' => true, '--limit' => 20, '--cursor' => $first['manifest']['extra']['scan']['next_cursor']]);

    expect($first['manifest']['count'])->toBe(20)
        ->and($second['manifest']['count'])->toBe(10)
        ->and($second['manifest']['extra']['scan']['next_cursor'])->toBeNull()
        ->and(scanRun(['--scan' => true, '--limit' => 500])['manifest']['count'])->toBe(35);
});

it('cuts a limit above the cap to the cap', function (): void {
    scanSeed(520);

    $page = scanRun(['--scan' => true, '--limit' => 100000]);

    expect($page['manifest']['count'])->toBe(500)
        ->and($page['manifest']['extra']['scan']['limit'])->toBe(500)
        ->and($page['manifest']['extra']['scan']['next_cursor'])->toBeString();
});

it('writes nothing and records no audit row', function (): void {
    scanSeed(10);
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $page = scanRun(['--scan' => true, '--limit' => 5]);
    scanRun(['--scan' => true, '--limit' => 5, '--cursor' => $page['manifest']['extra']['scan']['next_cursor']]);
    Artisan::call('chatom:repair', ['projection' => SCAN_PROJECTION, '--scan' => true]);

    expect($writes)->toBe([])
        ->and(DB::table('chatom_messages')->whereNotNull('thread_root_id')->count())->toBe(0);
});

it('refuses --scan together with --apply and writes nothing', function (): void {
    scanSeed(3);

    $result = scanRun(['--scan' => true, '--apply' => true]);

    expect($result['exit'])->not->toBe(0)
        ->and(DB::table('chatom_messages')->whereNotNull('thread_root_id')->count())->toBe(0);
});

it('applies exactly the ids of a scan page with the digest the scan printed', function (): void {
    scanSeed(8);
    $page = scanRun(['--scan' => true, '--limit' => 3]);
    $ids = $page['manifest']['ids'];

    $applied = scanRun(['--id' => $ids, '--digest' => $page['manifest']['digest'], '--apply' => true]);
    $fixed = DB::table('chatom_messages')->whereNotNull('thread_root_id')->orderBy('id')->pluck('id')->map(strval(...))->all();

    expect($page['manifest']['count'])->toBe(3)
        ->and($page['manifest']['drifted'])->toBe(3)
        ->and($applied['exit'])->toBe(0)
        ->and($fixed)->toBe($ids)
        ->and(scanRun(['--id' => [...$ids, (string) Str::uuid7()], '--digest' => $page['manifest']['digest'], '--apply' => true])['manifest']['reason'])->toBe('digest_mismatch');
});

it('reports an empty scan of a space without replies', function (): void {
    $page = scanRun(['--scan' => true]);

    expect($page['exit'])->toBe(0)
        ->and($page['manifest']['count'])->toBe(0)
        ->and($page['manifest']['extra']['scan']['next_cursor'])->toBeNull();
});

it('rejects a cursor it did not issue', function (): void {
    scanSeed(3);

    $result = scanRun(['--scan' => true, '--cursor' => 'not-a-cursor']);

    expect($result['exit'])->not->toBe(0);
});

it('answers REPAIR_SCAN_UNSUPPORTED for a rebuilder that cannot enumerate', function (): void {
    $code = Artisan::call('chatom:repair', ['projection' => 'PRJ-MEMBER-COUNT', '--scan' => true]);

    expect($code)->not->toBe(0)
        ->and(Artisan::output())->toContain('repair_scan_unsupported')->toContain('projection_not_enumerable');
});
