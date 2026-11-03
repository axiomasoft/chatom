<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->workspace = sys_get_temp_dir().'/chatom-consumer-cleanup-'.bin2hex(random_bytes(6));
    $this->files = new Filesystem;
    foreach (['repository', 'work/app', 'work/other', 'receipts'] as $path) {
        $this->files->ensureDirectoryExists($this->workspace.'/'.$path);
    }
});

afterEach(function (): void {
    $this->files->deleteDirectory($this->workspace);
});

function consumerCleanupProcess(string $workspace, string $body): Process
{
    $process = new Process(['bash', '--noprofile', '--norc', '-c', 'set -euo pipefail
ROOT="$1/repository"
WORK_ROOT="$1/work"
RECEIPTS="$1/receipts"
source "$2"
'.$body, 'consumer-cleanup', $workspace, dirname(__DIR__, 3).'/scripts/consumer-workspace.sh']);
    $process->run();

    return $process;
}

it('removes its installed application on success and failure while retaining compact reports', function (int $exit): void {
    $process = consumerCleanupProcess($this->workspace, 'consumer_work_track "$WORK_ROOT/app"
trap consumer_work_on_exit EXIT
mkdir "$WORK_ROOT/app/vendor"
printf copied > "$WORK_ROOT/app/vendor/source.php"
printf "{}" > "$WORK_ROOT/app/lifecycle-report.json"
exit '.$exit);

    expect($process->getExitCode())->toBe($exit)
        ->and(is_dir($this->workspace.'/work/app'))->toBeFalse()
        ->and(file_exists($this->workspace.'/work/app.chatom-owner'))->toBeFalse()
        ->and(file_get_contents($this->workspace.'/receipts/work-observations/app/lifecycle-report.json'))->toBe('{}')
        ->and(is_dir($this->workspace.'/work/other'))->toBeTrue()
        ->and(is_dir($this->workspace.'/repository'))->toBeTrue();
})->with([0, 17]);

it('refuses a canonical directory and an existing unowned application', function (): void {
    file_put_contents($this->workspace.'/work/app/existing.php', 'unowned');
    foreach (['"$ROOT"', '"$WORK_ROOT/app"', '"$WORK_ROOT"'] as $path) {
        $process = consumerCleanupProcess($this->workspace, 'consumer_work_track '.$path);
        expect($process->getExitCode())->toBe(1);
    }
    expect(file_get_contents($this->workspace.'/work/app/existing.php'))->toBe('unowned')
        ->and(is_dir($this->workspace.'/repository'))->toBeTrue();
});

it('removes a completed row while retaining the current run artifacts until exit', function (): void {
    $process = consumerCleanupProcess($this->workspace, 'mkdir "$WORK_ROOT/artifacts"
consumer_work_track "$WORK_ROOT/artifacts"
consumer_work_track "$WORK_ROOT/app"
trap consumer_work_on_exit EXIT
printf archive > "$WORK_ROOT/artifacts/package.zip"
consumer_work_cleanup "$WORK_ROOT/app"
test ! -d "$WORK_ROOT/app"
test -f "$WORK_ROOT/artifacts/package.zip"');
    expect($process->getExitCode())->toBe(0)
        ->and(is_dir($this->workspace.'/work/artifacts'))->toBeFalse()
        ->and(is_dir($this->workspace.'/work/app'))->toBeFalse();
});

it('refuses cleanup after an ownership marker changes', function (): void {
    $process = consumerCleanupProcess($this->workspace, 'consumer_work_track "$WORK_ROOT/app"
printf different-run > "$WORK_ROOT/app.chatom-owner"
consumer_work_cleanup');
    expect($process->getExitCode())->toBe(1)
        ->and(is_dir($this->workspace.'/work/app'))->toBeTrue();
});

it('does not follow a replacement symlink into another application', function (): void {
    $process = consumerCleanupProcess($this->workspace, 'consumer_work_track "$WORK_ROOT/app"
mv "$WORK_ROOT/app" "$WORK_ROOT/moved"
ln -s "$WORK_ROOT/other" "$WORK_ROOT/app"
consumer_work_cleanup');
    expect($process->getExitCode())->toBe(1)
        ->and(is_dir($this->workspace.'/work/other'))->toBeTrue()
        ->and(is_dir($this->workspace.'/work/moved'))->toBeTrue();
});

it('redirects observations out of tracked repository tests receipts by default', function (): void {
    $this->files->ensureDirectoryExists($this->workspace.'/repository/tests/Consumer/receipts');
    $process = consumerCleanupProcess($this->workspace, 'RECEIPTS="$ROOT/tests/Consumer/receipts"
consumer_work_track "$WORK_ROOT/app"
trap consumer_work_on_exit EXIT
printf "{}" > "$WORK_ROOT/app/report.json"');

    expect($process->getExitCode())->toBe(0)
        ->and(is_dir($this->workspace.'/repository/tests/Consumer/receipts/work-observations'))->toBeFalse()
        ->and(file_get_contents($this->workspace.'/repository/var/consumer-observations/app/report.json'))->toBe('{}');
});
