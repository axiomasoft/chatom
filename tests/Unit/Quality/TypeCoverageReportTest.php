<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->coverageRoot = sys_get_temp_dir().'/chatom-type-report-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->mkdir([$this->coverageRoot.'/scripts/quality', $this->coverageRoot.'/bin', $this->coverageRoot.'/source', $this->coverageRoot.'/outside']);
    $repository = dirname(__DIR__, 3);
    $files->copy($repository.'/scripts/test-type-coverage.sh', $this->coverageRoot.'/scripts/test-type-coverage.sh');

    $files->copy($repository.'/scripts/quality/TypeCoverageReport.php', $this->coverageRoot.'/scripts/quality/TypeCoverageReport.php');
    symlink($repository.'/vendor', $this->coverageRoot.'/vendor');
    file_put_contents($this->coverageRoot.'/phpunit.xml', '<phpunit><source><include><directory>source</directory></include></source></phpunit>');
    foreach (['a.php' => '<?php final class First {}', 'b.php' => '<?php final class Second {}', 'ignored.blade.php' => '<?php echo "view";', 'IgnoredTrait.php' => '<?php trait Ignored {}', 'not-php.txt' => 'text'] as $name => $content) {
        file_put_contents($this->coverageRoot.'/source/'.$name, $content);
    }
    file_put_contents($this->coverageRoot.'/outside/unselected.php', '<?php final class Unselected {}');
    // The fixture producer emits a declared JSON report and succeeds. It does not analyze package code.
    file_put_contents($this->coverageRoot.'/bin/php8.4', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
    vendor/bin/phpstan|scripts/quality-policy.php) exit 0 ;;
    vendor/bin/pest)
        printf '%s' "${FORK_MEM_PER_PROC-}" > memory-budget.txt
        for argument in "$@"; do
            case "$argument" in
                --type-coverage-json=*) cp "$TYPE_REPORT_FIXTURE" "${argument#*=}" ;;
            esac
        done
        exit 0 ;;
    scripts/quality/TypeCoverageReport.php) exec "$TYPE_REPORT_PHP" "$@" ;;
esac
exit 90
SH);
    chmod($this->coverageRoot.'/bin/php8.4', 0755);
});

afterEach(function (): void {
    new Filesystem()->remove($this->coverageRoot);
});

/** @param list<string> $paths */
function typeCoverageFixtureRun(string $root, array $paths, ?string $memory = null): Process
{
    $rows = array_map(static fn (string $path): array => ['file' => $path, 'uncoveredLines' => [], 'uncoveredLinesIgnored' => [], 'percentage' => 100], $paths);
    file_put_contents($root.'/report.json', json_encode(['format' => 'pest', 'coverage-min' => 99.5, 'result' => $rows, 'total' => 100], JSON_THROW_ON_ERROR));
    $process = new Process(['bash', $root.'/scripts/test-type-coverage.sh'], cwd: $root, env: [
        'PATH' => $root.'/bin:'.getenv('PATH'),
        'TYPE_REPORT_PHP' => PHP_BINARY,
        'TYPE_REPORT_FIXTURE' => $root.'/report.json',
        'FORK_MEM_PER_PROC' => $memory ?? false,
    ]);
    $process->run();

    return $process;
}

it('rejects incomplete duplicate and unexpected rows even when the type producer succeeds', function (array $paths, string $diagnostic): void {
    $process = typeCoverageFixtureRun($this->coverageRoot, $paths);

    expect($process->getExitCode())->toBe(1, $process->getOutput().$process->getErrorOutput())
        ->and($process->getErrorOutput())->toContain($diagnostic);
})->with([
    'omitted worker result' => [['source/a.php'], 'missing'],
    'duplicated row' => [['source/a.php', 'source/b.php', 'source/a.php'], 'duplicate'],
    'unexpected source' => [['source/a.php', 'source/b.php', 'outside/unselected.php'], 'unexpected'],
]);

it('accepts an exact complete report and preserves the caller memory budget', function (?string $memory, string $expected): void {
    $process = typeCoverageFixtureRun($this->coverageRoot, ['source/b.php', 'source/a.php'], $memory);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and(file_get_contents($this->coverageRoot.'/memory-budget.txt'))->toBe($expected)
        ->and($process->getOutput())->toContain('2 source files');
})->with(['conservative default' => [null, '8589934592'], 'explicit caller setting' => ['1073741824', '1073741824']]);
