<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Tests\Feature\Lifecycle\RecordContextJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

it('stops on queue restart and processes the remaining job with identical definitions', function (): void {
    $this->loadLaravelMigrations();
    expect(Schema::hasTable('jobs'))->toBeTrue();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing']);
    ChatomConfig::override(['chatom.drivers.presence' => 'array', 'chatom.plugins.disabled' => ['chatom.presence']]);
    RecordContextJob::$seen = [];
    Cache::forget('illuminate:queue:restart');
    Queue::push(new RecordContextJob(restart: true));
    Queue::push(new RecordContextJob);
    $options = ['database', '--stop-when-empty' => true, '--max-jobs' => 2, '--sleep' => 0, '--timeout' => 30, '--memory' => 1024];

    $this->artisan('queue:work', $options)->assertExitCode(0);
    expect(RecordContextJob::$seen)->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(Cache::get('illuminate:queue:restart'))->not->toBeNull();

    $this->artisan('queue:work', $options)->assertExitCode(0);
    $seen = RecordContextJob::$seen;
    expect($seen)->toHaveCount(2)
        ->and($seen[0]['manager'] !== $seen[1]['manager'])->toBeTrue()
        ->and($seen[0]['definitions']->digest)->toBe($seen[1]['definitions']->digest)
        ->and(array_column($seen, 'leaked'))->toBe([false, false])
        ->and(DB::table('jobs')->count())->toBe(0);
    Cache::forget('illuminate:queue:restart');
});
