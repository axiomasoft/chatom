<?php

declare(strict_types=1);

use ChatomTooling\Quality\MutationCoverage;
use ChatomTooling\Quality\MutationReport;
use Illuminate\Filesystem\Filesystem;

require_once dirname(__DIR__, 3).'/scripts/quality/MutationPlan.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationReport.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationCoverage.php';

/** @var list<string> */
$mutationReportDirs = [];

afterEach(function () use (&$mutationReportDirs): void {
    $files = new Filesystem;
    foreach ($mutationReportDirs as $directory) {
        $files->deleteDirectory($directory);
    }
    $mutationReportDirs = [];
});

function mutationReportFixture(int $total = 100, int $killed = 74, int $uncovered = 20): array
{
    return ['stats' => ['totalMutantsCount' => $total, 'killedCount' => $killed, 'killedByStaticAnalysisCount' => 0, 'notCoveredCount' => $uncovered, 'escapedCount' => $total - $killed - $uncovered, 'errorCount' => 0, 'syntaxErrorCount' => 0, 'skippedCount' => 0, 'ignoredCount' => 0, 'timeOutCount' => 0, 'msi' => $total === 0 ? 0 : 100 * $killed / $total, 'coveredCodeMsi' => $total === $uncovered ? 0 : 100 * $killed / ($total - $uncovered)]];
}

function mutationStoredReport(array $report, string $fingerprint = 'current', int $exit = 0): string
{
    global $mutationReportDirs;
    $directory = dirname(__DIR__, 3).'/var/mutation-report-test-'.bin2hex(random_bytes(5));
    $mutationReportDirs[] = $directory;
    mkdir($directory, 0777, true);
    $file = $directory.'/infection.json';
    file_put_contents($file, json_encode($report, JSON_THROW_ON_ERROR));
    file_put_contents($directory.'/identity.json', json_encode(['fingerprint' => $fingerprint, 'reportSha256' => hash_file('sha256', $file), 'initialSuiteExit' => 0, 'infectionExit' => $exit], JSON_THROW_ON_ERROR));

    return $file;
}

it('keeps total MSI distinct from covered MSI and refuses below-floor general', function (): void {
    $scores = MutationReport::scores(mutationReportFixture());
    expect($scores['msi'])->toBe(74.0)->and($scores['coveredMsi'])->toBe(92.5)
        ->and(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture()), 'current', [75, 90]))->toThrow(RuntimeException::class, 'thresholds');
});

it('accepts real security thresholds and counts errors timeouts using Infection semantics', function (): void {
    $report = mutationReportFixture(100, 96, 0);
    expect(MutationReport::check(mutationStoredReport($report), 'current', [95, 95])['msi'])->toBe(96.0);
    $report['stats']['killedCount'] = 93;
    $report['stats']['errorCount'] = 1;
    $report['stats']['syntaxErrorCount'] = 1;
    $report['stats']['timeOutCount'] = 1;
    expect(MutationReport::scores($report)['msi'])->toBe(96.0);
});

it('rejects each zone floor and covered MSI independently', function (): void {
    expect(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture(100, 94, 0)), 'current', [95, 95]))
        ->toThrow(RuntimeException::class, 'thresholds');
    expect(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture(100, 89, 0)), 'current', [90, 90]))
        ->toThrow(RuntimeException::class, 'thresholds');
    // Total MSI 89.9 passes the general 75 floor; only covered MSI must reject it.
    expect(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture(1000, 899, 0)), 'current', [75, 90]))
        ->toThrow(RuntimeException::class, 'thresholds');
});

it('does not round a below-floor value into acceptance', function (): void {
    $report = mutationReportFixture(10001, 7500, 0);
    $report['stats']['msi'] = round($report['stats']['msi'], 2);
    $report['stats']['coveredCodeMsi'] = $report['stats']['msi'];
    expect(fn () => MutationReport::check(mutationStoredReport($report), 'current', [75, 75]))->toThrow(RuntimeException::class, 'thresholds');
});

it('refuses missing stale modified and failed-run reports', function (): void {
    expect(fn () => MutationReport::check('/missing/infection.json', 'current', [75, 90]))->toThrow(RuntimeException::class)
        ->and(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture()), 'stale', [75, 90]))->toThrow(RuntimeException::class, 'fingerprint')
        ->and(fn () => MutationReport::check(mutationStoredReport(mutationReportFixture(), 'current', 1), 'current', [75, 90]))->toThrow(RuntimeException::class, 'did not pass');
    $file = mutationStoredReport(mutationReportFixture());
    file_put_contents($file, json_encode(mutationReportFixture(100, 96, 0)));
    expect(fn () => MutationReport::check($file, 'current', [75, 90]))->toThrow(RuntimeException::class, 'fingerprint');
});

it('refuses zero mutants malformed totals score drift and denominator exclusions', function (): void {
    expect(fn () => MutationReport::scores(mutationReportFixture(0, 0, 0)))->toThrow(RuntimeException::class, 'Zero');
    foreach (['totalMutantsCount', 'msi', 'ignoredCount', 'skippedCount'] as $key) {
        $report = mutationReportFixture();
        $report['stats'][$key]++;
        expect(fn () => MutationReport::scores($report))->toThrow(RuntimeException::class);
    }
    expect(fn () => MutationReport::scores(['stats' => []]))->toThrow(RuntimeException::class, 'Malformed');
});

it('refuses wildcard and stale equivalent ledger entries', function () use (&$mutationReportDirs): void {
    $directory = dirname(__DIR__, 3).'/var/mutation-ledger-test-'.bin2hex(random_bytes(5));
    $mutationReportDirs[] = $directory;
    mkdir($directory.'/tests/Arch', 0777, true);
    $entry = ['path' => '*', 'line' => 1, 'mutator' => 'ignore-all', 'reason' => 'equivalent', 'test' => 'a.php', 'sha256' => 'old'];
    file_put_contents($directory.'/tests/Arch/mutation-equivalents.json', json_encode(['entries' => [$entry]]));
    expect(fn () => MutationReport::ledger($directory))->toThrow(RuntimeException::class, 'Wildcard');
});

it('refuses missing coverage reports even with an otherwise current identity', function () use (&$mutationReportDirs): void {
    $directory = dirname(__DIR__, 3).'/var/mutation-coverage-test-'.bin2hex(random_bytes(5));
    $mutationReportDirs[] = $directory;
    mkdir($directory, 0777, true);
    file_put_contents($directory.'/identity.json', '{"fingerprint":"current","initialSuiteExit":0}');
    expect(fn () => (new MutationCoverage(dirname(__DIR__, 3)))->verify($directory, 'current'))->toThrow(RuntimeException::class, 'coverage');
});

it('binds nested coverage XML as well as the index and JUnit', function () use (&$mutationReportDirs): void {
    $directory = dirname(__DIR__, 3).'/var/mutation-nested-test-'.bin2hex(random_bytes(5));
    $mutationReportDirs[] = $directory;
    mkdir($directory.'/coverage-xml/Internal', 0777, true);
    $files = ['coverage-xml/Internal/Guard.php.xml', 'coverage-xml/index.xml', 'junit.xml'];
    $hashes = [];
    foreach ($files as $file) {
        file_put_contents($directory.'/'.$file, '<report/>');
        $hashes[$file] = hash_file('sha256', $directory.'/'.$file);
    }
    file_put_contents($directory.'/identity.json', json_encode(['fingerprint' => 'current', 'initialSuiteExit' => 0, 'reports' => $hashes]));
    $coverage = new MutationCoverage(dirname(__DIR__, 3));
    $coverage->verify($directory, 'current');
    file_put_contents($directory.'/'.$files[0], '<altered/>');
    expect(fn () => $coverage->verify($directory, 'current'))->toThrow(RuntimeException::class, 'coverage');
});
