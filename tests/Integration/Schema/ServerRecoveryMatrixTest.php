<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Tests\Support\Composition\ForumPortFixture as Forum;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);
beforeEach(fn () => Forum::configure());

it('serializes concurrent production votes and accepted answers with independent server sessions', function (string $action): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('not_applicable: SQLite has one writer; independent server row-lock contention requires PostgreSQL or MySQL.');
    }
    $topic = Forum::topic('Recovery matrix contention');
    $first = Forum::post($topic, 'first answer');
    $second = $action === 'vote' ? $first : Forum::post($topic, 'second answer');
    $workers = [];

    try {
        foreach ([$first, $second] as $index => $message) {
            $path = tempnam(sys_get_temp_dir(), 'p51-race-');
            file_put_contents($path, json_encode([
                'connection' => $topic->getConnection()->getConfig(),
                'tables' => ['channel' => (new ForumChannel)->getTable(), 'topic' => (new ForumTopic)->getTable(),
                    'score' => (new ForumMessageVoteStat)->getTable(), 'message' => (new ForumMessage)->getTable()],
                'channel' => (string) $topic->channel_id, 'message' => (string) $message->getKey(), 'action' => $action,
                'actor' => $action === 'vote' && $index === 1 ? Forum::MEMBER : Forum::OWNER,
                'vote' => $index === 0 ? 1 : -1, 'pause' => $index === 0 ? 'channel' : null,
            ], JSON_THROW_ON_ERROR));
            $input = new InputStream;
            $process = new Process([PHP_BINARY, 'tests/Support/Composition/bin/forum-ranking-actor.php', $path], getcwd());
            $process->setInput($input)->setTimeout(30)->start();
            $workers[] = [$process, $input, $path];
            $barrier = $index === 0 ? '"locked":"channel"' : '"want":"channel"';
            expect($process->waitUntil(static fn () => str_contains($process->getOutput(), $barrier)))
                ->toBeTrue($process->getErrorOutput().$process->getOutput());
        }
        // The second operation has reached the held row; it cannot have committed around the first.
        expect($workers[1][0]->isRunning())->toBeTrue()
            ->and($workers[1][0]->getOutput())->not->toContain('"done":true');
        $workers[0][1]->write("continue\n");
        $sessions = [];
        foreach ($workers as [$process, $input]) {
            $input->close();
            expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());
            $events = array_filter(array_map(static fn ($line) => json_decode($line, true), explode("\n", $process->getOutput())), 'is_array');
            $sessions[] = array_column($events, 'session')[0];
            expect(array_column($events, 'locked')[0])->toBe('channel')
                ->and($process->getOutput())->toContain('"done":true');
        }
        expect($sessions[0])->not->toBe($sessions[1]);

        if ($action === 'vote') {
            $stat = ForumMessageVoteStat::query()->findOrFail($first->getKey());
            expect(ForumMessageVote::query()->where('message_id', $first->getKey())->count())->toBe(2)
                ->and($stat->up_count)->toBe(1)->and($stat->down_count)->toBe(1)->and($stat->score)->toBe(0);
        } else {
            expect((string) $topic->fresh()->accepted_message_id)->toBe((string) $second->getKey())
                ->and(ForumTopic::query()->whereKey($topic->channel_id)->count())->toBe(1);
        }
    } finally {
        foreach ($workers as [$process, $input, $path]) {
            $input->close();

            if ($process->isRunning()) {
                $process->stop();
            }
            unlink($path);
        }
    }
})->with(['vote', 'accept']);
