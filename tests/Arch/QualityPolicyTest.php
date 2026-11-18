<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Poll\Data\PollData;
use Chatom\VoiceMessage\Data\VoiceMessageData;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/** @param Closure(string): void $change */
function runQualityFixture(Closure $change, bool $final = false, string $mode = 'strict'): Process
{
    $root = sys_get_temp_dir().'/chatom-quality-'.bin2hex(random_bytes(8));
    $repository = dirname(__DIR__, 2);
    mkdir($root, 0777, true);

    try {
        // Source roots come from the ownership catalogue of the tree (OwnersCatalogue), one owner per package.
        foreach (['core', 'testkit'] as $owner) {
            mkdir($root.'/packages/'.$owner.'/src', 0777, true);
            file_put_contents($root.'/packages/'.$owner.'/src/Stub.php', "<?php\ndeclare(strict_types=1);\n");
            file_put_contents($root.'/packages/'.$owner.'/composer.json', json_encode([
                'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
                'extra' => ['chatom' => ['owns' => ['paths' => ['packages/'.$owner.'/src']]]],
            ], JSON_THROW_ON_ERROR));
        }
        mkdir($root.'/bench/src', 0777, true);
        mkdir($root.'/config');
        mkdir($root.'/tests/Arch/Support', 0777, true);
        symlink($repository.'/vendor', $root.'/vendor');
        symlink($repository.'/tests/Arch/Support/ApiSurface.php', $root.'/tests/Arch/Support/ApiSurface.php');
        file_put_contents($root.'/tests/Arch/quality-policy.json', '{"members":{},"nonfinal":{}}');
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
            unlink($root.'/packages/testkit/src/Stub.php');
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

test('strict policy validates PHP configuration includes without changing its scope', function (string $mutation, ?string $code): void {
    $process = runQualityFixture(static function (string $root) use ($mutation): void {
        $config = match ($mutation) {
            'valid' => ['services' => [['class' => stdClass::class]]],
            'ignore' => ['parameters' => ['ignoreErrors' => ['#.*#']]],
            'nested' => ['includes' => ['hidden.neon']],
            'cycle' => ['includes' => ['extension.neon.php']],
            'invalid' => 'not a configuration map',
        };
        file_put_contents($root.'/config/extension.neon.php', '<?php $root = "/unrelated"; return '.var_export($config, true).';');
        file_put_contents($root.'/config/hidden.neon', "parameters:\n    ignoreErrors: ['#.*#']\n");
        file_put_contents($root.'/phpstan.neon', "    - config/extension.neon.php\n", FILE_APPEND);
    }, final: true);

    expect($process->getExitCode())->toBe($code === null ? 0 : 1);

    if ($code !== null) {
        expect($process->getErrorOutput())->toContain($code);
    }
})->with([
    ['valid', null], ['ignore', 'POLICY_IGNORE'], ['nested', 'POLICY_IGNORE'],
    ['cycle', 'POLICY_INCLUDE'], ['invalid', 'POLICY_CONFIG'],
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
    $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/test-quality-packages.sh', '--packages=testkit,delivery']);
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
#[\Packman\Attributes\Spi(kind: \Packman\Attributes\SpiKind::Implement, since: '1.0')]
trait PublicSurface
{
    public function apply(\Chatom\Spaces\Data\SpaceId $id, $value): void {}
}
PHP, 'POLICY_TYPE Chatom\Fixture\PublicSurface::apply#param:value'],
    [<<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Packman\Attributes\Api(since: '1.0')]
final class PublicSurface
{
    /** @return mixed */
    public function payload(): mixed { return []; }
}
PHP, 'POLICY_MIXED Chatom\Fixture\PublicSurface::payload#return'],
    [<<<'PHP'
<?php
namespace Chatom\Fixture;
#[\Packman\Attributes\Api(since: '1.0')]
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
#[\Packman\Attributes\Api(since: '1.0')]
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

test('hygiene scans comments without rejecting literals or qualified rationale', function (string $source, ?string $code): void {
    $process = runQualityFixture(static function (string $root) use ($source): void {
        file_put_contents($root.'/packages/testkit/src/Probe.php', "<?php\ndeclare(strict_types=1);\n".$source);
    }, mode: 'hygiene');
    expect($process->getExitCode())->toBe($code === null ? 0 : 1);

    if ($code !== null) {
        expect($process->getErrorOutput())->toContain($code, 'Probe.php:3');
    }
})->with([
    ["\$value = 'Slice6 Part 2 TODO(slice-6) P12.4 D19';", null],
    ["\$value = 'PLAN2.D19 research/P07-design.md D-P07-12';", null],
    ['// Preserve canonical key order so retries compare the same intent.', null],
    ['// Review fixture ordering before send; see plan2.md and the preaudit F1 notes.', null],
    ['// Review findings are archived; fix 1 flaky test.', null],
    ['/** @template T @param T $value @return T @throws RuntimeException */', null],
    ['// Slice6: implemented in this item.', 'POLICY_COMMENT'],
    ['/** TODO(slice-6): implement later. */', 'POLICY_COMMENT'],
    ['// Part 2 implementation.', 'POLICY_COMMENT'],
    ['// P12.4 implementation.', 'POLICY_COMMENT'],
    ['/** D19 contract. */', 'POLICY_COMMENT'],
    ['// PLAN2.D19: preserve canonical key order so retries compare the same intent.', 'POLICY_COMMENT'],
    ['// See research/P07-design.md for the catalog.', 'POLICY_COMMENT'],
    ['/** Gate an extension node (§Ex-7). */', 'POLICY_COMMENT'],
    ['/** Reject a collision (review FIX 3). */', 'POLICY_COMMENT'],
    ['/** Frozen after migrate (D-P07-12). */', 'POLICY_COMMENT'],
]);

test('hygiene requires strict types as the first statement in every source owner', function (string $source, bool $valid): void {
    $process = runQualityFixture(static function (string $root) use ($source): void {
        file_put_contents($root.'/bench/src/Probe.php', $source);
    }, mode: 'hygiene');
    expect($process->getExitCode())->toBe($valid ? 0 : 1);

    if (! $valid) {
        expect($process->getErrorOutput())->toContain('POLICY_STRICT', '/bench/src/Probe.php');
    }
})->with([
    ["<?php\n/** rationale */\ndeclare(strict_types=1);", true],
    ['<?php declare(strict_types=0);', false],
    ['<?php namespace Fixture; final class Probe {}', false],
    ['<?php declare(ticks=1); declare(strict_types=1);', false],
    ['<?php declare(strict_types=1, ticks=1);', false],
    ['<?php declare(strict_types=1); declare(strict_types=0);', false],
]);

test('hygiene enforces concrete finality and exact live extension entries', function (string $kind, bool $valid): void {
    $process = runQualityFixture(static function (string $root) use ($kind): void {
        $class = $kind === 'abstract' ? 'abstract class' : ($kind === 'final' || $kind === 'stale' ? 'final class' : 'class');
        file_put_contents($root.'/packages/core/src/Probe.php', '<?php declare(strict_types=1); namespace Fixture; '.$class.' Probe {}');
        $entries = match ($kind) {
            'exact', 'stale' => ['Fixture\\Probe' => ['reason' => 'Consumer inheritance fixture', 'test' => 'tests/Arch/fixture-test.php']],
            'wildcard' => ['Fixture\\*' => ['reason' => 'fixture', 'test' => 'tests/Arch/fixture-test.php']],
            'untested' => ['Fixture\\Probe' => ['reason' => 'fixture', 'test' => 'tests/Arch/missing.php']],
            'unexplained' => ['Fixture\\Probe' => ['reason' => '', 'test' => 'tests/Arch/fixture-test.php']],
            default => [],
        };
        file_put_contents($root.'/tests/Arch/quality-policy.json', json_encode(['members' => [], 'nonfinal' => $entries], JSON_THROW_ON_ERROR));
    }, mode: 'hygiene');
    expect($process->getExitCode())->toBe($valid ? 0 : 1);

    if (! $valid) {
        expect($process->getErrorOutput())->toContain('POLICY_FINAL');
    }
})->with([
    ['exact', true], ['final', true], ['abstract', true], ['missing', false],
    ['wildcard', false], ['untested', false], ['unexplained', false], ['stale', false],
]);

test('hygiene validates readonly declarations without loading invalid classes', function (string $declarations, bool $valid): void {
    $process = runQualityFixture(static function (string $root) use ($declarations): void {
        file_put_contents($root.'/packages/core/src/Probe.php', '<?php declare(strict_types=1); namespace Fixture; '.$declarations);
    }, mode: 'hygiene');
    expect($process->getExitCode())->toBe($valid ? 0 : 1);

    if (! $valid) {
        expect($process->getErrorOutput())->toContain('POLICY_READONLY');
    }
})->with([
    ['final readonly class Probe { public function __construct(public string $value = "ok") {} }', true],
    ['final class Probe { public int $count = 0; public function increment(): void { $this->count++; } }', true],
    ['abstract readonly class Base {} final readonly class Probe extends Base {}', true],
    ['abstract class Base {} final readonly class Probe extends Base {}', false],
    ['abstract readonly class Base {} final class Probe extends Base {}', false],
    ['final readonly class Probe { public static int $value; }', false],
    ['final readonly class Probe { public $value; }', false],
    ['final readonly class Probe { public string $value = "bad"; }', false],
    ['final readonly class Probe { public function __construct(public $value) {} }', false],
    ['$probe = new readonly class { public static int $value; };', false],
    ['trait State { public int $value; } final readonly class Probe { use State; }', true],
    ['trait State { public int $value = 0; } trait Nested { use State; } final readonly class Probe { use Nested; }', false],
    ['trait State { public function __construct(public $value) {} } final readonly class Probe { use State; }', false],
]);

test('declared extension roots accept consumer subclasses with matching mutability', function (string $parent): void {
    $base = new ReflectionClass($parent);
    $child = 'Chatom\\Tests\\QualityFixtures\\Consumer'.$base->getShortName();
    $modifier = $base->isReadOnly() ? 'readonly ' : '';
    eval('namespace Chatom\\Tests\\QualityFixtures; '.$modifier.'class Consumer'.$base->getShortName().' extends \\'.$parent.' {}');
    $consumer = new ReflectionClass($child);

    expect($consumer->isSubclassOf($parent))->toBeTrue()
        ->and($consumer->isReadOnly())->toBe($base->isReadOnly());

    if ($parent === InvalidConfigurationException::class) {
        $error = $child::fromProblems(['fixture.key: invalid']);
        expect($error)->toBeInstanceOf($child)
            ->and($error->problems())->toBe(['fixture.key: invalid']);
    }
})->with([
    ChannelPolicy::class,
    MessagePolicy::class,
    InvalidConfigurationException::class,
    ForumSpaceProvider::class,
    PollData::class,
    VoiceMessageData::class,
    FakeMediaProbe::class,
    OutboxMessage::class,
    IdempotencyReceipt::class,
    WebhookEndpoint::class,
    WebhookDelivery::class,
]);
