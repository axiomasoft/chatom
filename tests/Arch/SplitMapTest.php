<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Architecture\TestPlacement;
use ChatomTooling\Quality\ZoneMap;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/scripts/quality/ZoneMap.php';
require_once dirname(__DIR__).'/Fixtures/Architecture/TestPlacement.php';

it('rejects root fallback empty package suites and unexplained composition coverage', function (): void {
    $proofObservations = [];
    // The detector names every root composition test file; the observation keeps one stable line per rule.
    $stable = static fn (array $errors): array => array_values(array_unique(array_map(
        static fn (string $error): string => preg_replace('~^tests/Integration/Composition/Packages/\S+\.php: ~', '<composition test>: ', $error), $errors)));
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $reasons = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/root-test-reasons.json'), true, flags: JSON_THROW_ON_ERROR);
    $missing = $reasons;
    unset($missing['composition-packages']);
    $blank = $reasons;
    $blank['composition-packages'] = '  ';

    foreach (['missing-reason' => $missing, 'blank-reason' => $blank] as $name => $invalid) {
        $errors = TestPlacement::errors($root, $map, $invalid);
        ConformanceProofControl::observeFindings($stable($errors), $proofObservations, $name);
        expect($errors)->not->toBeEmpty()
            ->and(implode("\n", $errors))->toContain('tests/Integration/Composition/Packages/', 'missing root composition reason');
    }
    foreach (['../../tests', '../core/tests'] as $path) {
        $errors = ConformanceProofControl::observeFindings(TestPlacement::errors($root, $map, $reasons, [
            'forum' => '<phpunit><testsuites><testsuite name="invalid"><directory>'.$path.'</directory></testsuite></testsuites></phpunit>',
        ]), $proofObservations, 'suite-escape '.$path);
        expect($errors)->toContain('forum: suite escapes own tests: '.$path, 'forum: empty own suite');
    }
    expect(ConformanceProofControl::observeFindings(TestPlacement::errors($root, $map, $reasons, ['forum' => '<phpunit><testsuites/></phpunit>']), $proofObservations, 'empty-suite'))
        ->toContain('forum: empty own suite');
    ConformanceProofControl::verifyFindings('tests/Arch/SplitMapTest.php::rejects root fallback empty package suites and unexplained composition coverage', 'test-placement/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('maps every Composer package including testkit to its read-only split repository', function (): void {
    $root = dirname(__DIR__, 2);
    $map = json_decode((string) file_get_contents($root.'/split.json'), true, flags: JSON_THROW_ON_ERROR);
    $prefixes = array_keys($map);
    $packages = array_map(static fn (string $file): string => substr(dirname($file), strlen($root) + 1), glob($root.'/packages/*/composer.json') ?: []);
    sort($prefixes);
    sort($packages);

    expect($prefixes)->toBe($packages)
        ->and($map)->toHaveKey('packages/testkit');

    foreach ($map as $prefix => $entry) {
        $slug = basename($prefix);
        $manifest = json_decode((string) file_get_contents($root.'/'.$prefix.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($prefix)->toBe('packages/'.$slug)
            ->and($slug)->toMatch('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D')
            ->and(array_keys($entry))->toBe(['repo', 'name'])
            ->and($entry['repo'])->toBe('axiomasoft/chatom-'.$slug)
            ->and($entry['name'])->toBe('axiomasoft/chatom'.($slug === 'core' ? '' : '-'.$slug))
            ->and($manifest['name'])->toBe($entry['name']);
    }
});

it('cleans its dry-run ref on success and failure and preserves an existing ref', function (): void {
    $directory = sys_get_temp_dir().'/chatom-split-'.bin2hex(random_bytes(6));
    mkdir($directory.'/scripts/release', 0700, true);
    mkdir($directory.'/packages/probe', 0700, true);
    copy(dirname(__DIR__, 2).'/scripts/release/split-dry-run.sh', $directory.'/scripts/release/split-dry-run.sh');
    file_put_contents($directory.'/split.json', json_encode(['packages/probe' => ['repo' => 'axiomasoft/chatom-probe', 'name' => 'axiomasoft/chatom-probe']]));
    file_put_contents($directory.'/packages/probe/composer.json', '{"name":"axiomasoft/chatom-probe"}');
    $run = static function (array $command) use ($directory): Process {
        $process = new Process($command, $directory, [
            'GIT_AUTHOR_NAME' => 'Split test', 'GIT_AUTHOR_EMAIL' => 'split@example.invalid',
            'GIT_COMMITTER_NAME' => 'Split test', 'GIT_COMMITTER_EMAIL' => 'split@example.invalid',
        ], timeout: 60);
        $process->run();

        return $process;
    };

    try {
        foreach ([['git', 'init', '--quiet'], ['git', 'add', '.']] as $command) {
            expect($run($command)->getExitCode())->toBe(0);
        }
        $tree = $run(['git', 'write-tree']);
        expect($tree->getExitCode())->toBe(0);
        $commit = $run(['git', 'commit-tree', trim($tree->getOutput()), '-m', 'Isolated split fixture']);
        expect($commit->getExitCode())->toBe(0);
        $sha = trim($commit->getOutput());
        expect($run(['git', 'update-ref', 'HEAD', $sha])->getExitCode())->toBe(0);
        $beforeIndex = hash_file('sha256', $directory.'/.git/index');
        $beforeHead = $run(['git', 'rev-parse', 'HEAD'])->getOutput();

        $split = $run(['bash', 'scripts/release/split-dry-run.sh', 'probe']);
        expect($split->getExitCode())->toBe(0, $split->getOutput().$split->getErrorOutput())
            ->and($split->getOutput())->toContain('axiomasoft/chatom-probe')
            ->and($run(['git', 'for-each-ref', 'refs/split-dry-run'])->getOutput())->toBe('')
            ->and(hash_file('sha256', $directory.'/.git/index'))->toBe($beforeIndex)
            ->and($run(['git', 'rev-parse', 'HEAD'])->getOutput())->toBe($beforeHead);

        // The committed root has the wrong name: validation must fail after creating the temporary ref.
        file_put_contents($directory.'/packages/probe/composer.json', '{"name":"axiomasoft/wrong"}');
        expect($run(['git', 'add', 'packages/probe/composer.json'])->getExitCode())->toBe(0);
        $tree = $run(['git', 'write-tree']);
        $commit = $run(['git', 'commit-tree', trim($tree->getOutput()), '-p', $sha, '-m', 'Wrong split identity']);
        expect($commit->getExitCode())->toBe(0);
        expect($run(['git', 'update-ref', 'HEAD', trim($commit->getOutput())])->getExitCode())->toBe(0);
        $wrong = $run(['bash', 'scripts/release/split-dry-run.sh', 'probe']);
        expect($wrong->getExitCode())->not->toBe(0)
            ->and($wrong->getOutput().$wrong->getErrorOutput())->toContain('does not match split.json')
            ->and($run(['git', 'for-each-ref', 'refs/split-dry-run'])->getOutput())->toBe('');

        expect($run(['git', 'update-ref', 'refs/split-dry-run/probe', $sha])->getExitCode())->toBe(0);
        $collision = $run(['bash', 'scripts/release/split-dry-run.sh', 'probe']);
        expect($collision->getExitCode())->not->toBe(0)
            ->and($collision->getErrorOutput())->toContain('ref already exists')
            ->and(trim($run(['git', 'rev-parse', 'refs/split-dry-run/probe'])->getOutput()))->toBe($sha);

        foreach (['../core', 'unknown', 'core/v1.0.0'] as $slug) {
            expect($run(['bash', 'scripts/release/split-dry-run.sh', $slug])->getExitCode())->not->toBe(0);
        }
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
});
