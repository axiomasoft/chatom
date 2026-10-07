<?php

declare(strict_types=1);

use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/** @param Closure(string): void $change */
function runQualityFixture(Closure $change, bool $final = false, string $mode = 'strict'): Process
{
    $root = sys_get_temp_dir().'/chatom-quality-'.bin2hex(random_bytes(8));
    $repository = dirname(__DIR__, 2);
    mkdir($root, 0777, true);

    try {
        foreach (['core', 'testkit'] as $owner) {
            mkdir($root.'/packages/'.$owner.'/src', 0777, true);
            file_put_contents($root.'/packages/'.$owner.'/composer.json', json_encode([
                'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            ], JSON_THROW_ON_ERROR));
        }
        mkdir($root.'/bench/src', 0777, true);
        mkdir($root.'/config');
        mkdir($root.'/tests/Arch/Support', 0777, true);
        symlink($repository.'/vendor', $root.'/vendor');
        symlink($repository.'/tests/Arch/Support/ApiSurface.php', $root.'/tests/Arch/Support/ApiSurface.php');
        file_put_contents($root.'/tests/Arch/quality-policy.json', '{"members":{}}');
        file_put_contents($root.'/tests/Arch/fixture-test.php', '<?php');
        file_put_contents($root.'/config/rules.neon', str_replace('vendor/', '../vendor/', file_get_contents($repository.'/phpstan.rules.neon')));
        file_put_contents($root.'/phpstan.strict.neon', <<<'NEON'
includes:
    - config/rules.neon
parameters:
    paths:
        - packages/core/src
        - packages/testkit/src
        - bench/src
NEON);
        file_put_contents($root.'/phpstan-baseline.neon', "parameters:\n    ignoreErrors: []\n");
        file_put_contents($root.'/phpstan.neon', "includes:\n    - phpstan.strict.neon\n    - phpstan-baseline.neon\n");
        $change($root);
        $arguments = [PHP_BINARY];

        if ($mode === 'public-types') {
            $arguments = [...$arguments, '-d', 'auto_prepend_file='.$root.'/packages/core/src/PublicSurface.php'];
        }
        $arguments = [...$arguments, $repository.'/scripts/quality-policy.php', '--mode='.$mode, '--root='.$root];

        if ($final) {
            $arguments[] = '--final';
        }
        $process = new Process($arguments);
        $process->mustRun();

        return $process;
    } catch (ProcessFailedException $error) {
        return $error->getProcess();
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}

test('strict policy accepts all source owners and trusted extension defaults', function (): void {
    $process = runQualityFixture(static function (string $root): void {});
    expect($process->getExitCode())->toBe(0)->and($process->getOutput())->toContain('OK quality policy');
});

test('strict policy rejects weakened or incomplete configurations', function (string $mutation, string $code): void {
    $process = runQualityFixture(static function (string $root) use ($mutation): void {
        if ($mutation === 'level') {
            $path = $root.'/config/rules.neon';
            file_put_contents($path, str_replace('level: max', 'level: 6', file_get_contents($path)));
        } elseif ($mutation === 'source') {
            $path = $root.'/phpstan.strict.neon';
            file_put_contents($path, str_replace('        - packages/testkit/src', '', file_get_contents($path)));
        } elseif ($mutation === 'directory') {
            rmdir($root.'/packages/testkit/src');
        } elseif ($mutation === 'ignore') {
            file_put_contents($root.'/config/rules.neon', "\n    ignoreErrors: ['#.*#']\n", FILE_APPEND);
        } elseif ($mutation === 'exclude') {
            file_put_contents($root.'/phpstan.strict.neon', "\n    excludePaths:\n        analyse:\n            - packages/*/src/*\n", FILE_APPEND);
        } elseif ($mutation === 'cycle') {
            file_put_contents($root.'/config/rules.neon', "includes:\n    - ../phpstan.strict.neon\n");
        } elseif ($mutation === 'missing') {
            unlink($root.'/config/rules.neon');
        } elseif ($mutation === 'disabled') {
            file_put_contents($root.'/config/rules.neon', "\n    strictRules:\n        allRules: false\n", FILE_APPEND);
        } elseif ($mutation === 'replacement') {
            file_put_contents($root.'/config/rules.neon', "\n    ignoreErrors!: ['#.*#']\n", FILE_APPEND);
        }
    });
    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain($code, '/');
})->with([
    ['level', 'POLICY_LEVEL'], ['source', 'POLICY_SOURCE_ROOT'],
    ['directory', 'POLICY_SOURCE_ROOT'], ['ignore', 'POLICY_IGNORE'],
    ['exclude', 'POLICY_EXCLUDE'], ['cycle', 'POLICY_INCLUDE'],
    ['missing', 'POLICY_INCLUDE'], ['disabled', 'POLICY_RULES'], ['replacement', 'POLICY_RULES'],
]);

test('inline suppression detection reads PHP comments and preserves literal strings', function (bool $comment): void {
    $process = runQualityFixture(static function (string $root) use ($comment): void {
        file_put_contents($root.'/packages/testkit/src/Probe.php', $comment
            ? "<?php\n// @phpstan-ignore-next-line\n"
            : "<?php\n\$directive = '@phpstan-ignore-next-line';\n");
    });
    expect($process->getExitCode())->toBe($comment ? 1 : 0);

    if ($comment) {
        expect($process->getErrorOutput())->toContain('POLICY_SUPPRESSION', 'Probe.php:2');
    }
})->with([true, false]);

test('baseline emptiness is enforced only on final policy checks', function (bool $final): void {
    $process = runQualityFixture(static function (string $root): void {
        file_put_contents($root.'/phpstan-baseline.neon', "parameters:\n    ignoreErrors: ['#existing error#']\n");
    }, $final);
    expect($process->getExitCode())->toBe($final ? 1 : 0);

    if ($final) {
        expect($process->getErrorOutput())->toContain('POLICY_BASELINE');
    }
})->with([false, true]);

test('final policy accepts an empty baseline', function (): void {
    expect(runQualityFixture(static function (string $root): void {}, true)->getExitCode())->toBe(0);
});

test('quality runner rejects unavailable packages before installation', function (): void {
    $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/test-quality-packages.sh', '--packages=search,delivery']);
    $process->run();
    expect($process->getExitCode())->toBe(2)->and($process->getErrorOutput())->toContain('Unknown package: delivery')
        ->and($process->getOutput())->not->toContain('[packages]');
});

test('final policy verifies the config used by composer analyse', function (string $mutation, string $code): void {
    $process = runQualityFixture(static function (string $root) use ($mutation): void {
        if ($mutation === 'level') {
            file_put_contents($root.'/phpstan.neon', "parameters:\n    level: 6\n");
        } elseif ($mutation === 'source') {
            $file = $root.'/phpstan.strict.neon';
            file_put_contents($file, str_replace('        - packages/testkit/src', '', file_get_contents($file)));
        } else {
            file_put_contents($root.'/phpstan.neon', "\nparameters:\n    ignoreErrors: ['#.*#']\n", FILE_APPEND);
        }
    }, true);
    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain($code);
})->with([['level', 'POLICY_LEVEL'], ['source', 'POLICY_SOURCE_ROOT'], ['ignore', 'POLICY_IGNORE']]);

test('public type policy rejects untyped trait members and unbounded mixed PHPDoc', function (string $source, string $code): void {
    $process = runQualityFixture(static function (string $root) use ($source): void {
        file_put_contents($root.'/packages/core/src/PublicSurface.php', $source);
    }, mode: 'public-types');
    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain($code);
})->with([
    [<<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Chatom\Attributes\Spi(kind: \Chatom\Attributes\Spi::IMPLEMENT, since: '1.0')]
trait PublicSurface
{
    public function apply(\Chatom\Spaces\Data\SpaceId $id, $value): void {}
}
PHP, 'POLICY_TYPE Chatom\Fixture\PublicSurface::apply#param:value'],
    [<<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Chatom\Attributes\Api(since: '1.0')]
final class PublicSurface
{
    /** @return mixed */
    public function payload(): mixed { return []; }
}
PHP, 'POLICY_MIXED Chatom\Fixture\PublicSurface::payload#return'],
    [<<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Chatom\Attributes\Api(since: '1.0')]
final class PublicSurface
{
    /** @return array<string, mixed> */
    public function payload(): array { return []; }
}
PHP, 'POLICY_MIXED Chatom\Fixture\PublicSurface::payload#return'],
]);

test('public type policy accepts exact interop members and rejects stale entries', function (bool $stale): void {
    $process = runQualityFixture(static function (string $root) use ($stale): void {
        file_put_contents($root.'/packages/core/src/PublicSurface.php', <<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Chatom\Attributes\Api(since: '1.0')]
final class PublicSurface
{
    public function accept(mixed $value): void {}
}
PHP);
        $key = 'Chatom\\Fixture\\PublicSurface::accept#param:value';
        $members = $stale
            ? ['Chatom\\Fixture\\PublicSurface::removed#return' => ['reason' => 'fixture', 'test' => 'tests/Arch/fixture-test.php']]
            : [$key => ['reason' => 'interop fixture', 'test' => 'tests/Arch/fixture-test.php']];
        file_put_contents($root.'/tests/Arch/quality-policy.json', json_encode(['members' => $members], JSON_THROW_ON_ERROR));
    }, mode: 'public-types');
    expect($process->getExitCode())->toBe($stale ? 1 : 0);

    if ($stale) {
        expect($process->getErrorOutput())->toContain('stale exception');
    }
})->with([false, true]);
