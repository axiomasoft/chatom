<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Tests\Feature\Lifecycle\RecordContextJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->loadLaravelMigrations();
    expect(Schema::hasTable('jobs'))->toBeTrue();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing']);
    ChatomConfig::override(['chatom.drivers.presence' => 'array', 'chatom.plugins.disabled' => ['chatom.presence']]);
    RecordContextJob::$seen = [];
});

it('resets scoped services and public facade state between database daemon jobs', function (): void {
    Queue::push(new RecordContextJob);
    Queue::push(new RecordContextJob);

    $this->artisan('queue:work', ['database', '--stop-when-empty' => true, '--max-jobs' => 2, '--sleep' => 0, '--timeout' => 30, '--memory' => 1024])->assertExitCode(0);

    $seen = RecordContextJob::$seen;
    expect($seen)->toHaveCount(2)
        ->and($seen[0]['manager'] !== $seen[1]['manager'])->toBeTrue()
        ->and($seen[0]['chatom'] !== $seen[1]['chatom'])->toBeTrue()
        ->and($seen[0]['definitions'] === $seen[1]['definitions'])->toBeTrue()
        ->and(array_column($seen, 'leaked'))->toBe([false, false])
        ->and(DB::table('jobs')->count())->toBe(0);
});
