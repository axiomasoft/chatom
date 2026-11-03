<?php

declare(strict_types=1);

use ChatomTooling\Quality\MutationCoverage;
use ChatomTooling\Quality\MutationPlan;
use ChatomTooling\Quality\MutationRunner;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/scripts/quality/MutationPlan.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationReport.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationCoverage.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationRunner.php';

it('gives security precedence over consistency and classifies new source', function (): void {
    expect(MutationPlan::zone('packages/webhooks/src/Internal/Operations/VerifySignature.php'))->toBe('security')
        ->and(MutationPlan::zone('packages/core/src/Documents/Internal/Codec/Codec.php'))->toBe('consistency')
        ->and(MutationPlan::zone('packages/core/src/Unknown/NewThing.php'))->toBe('general');
    $path = 'packages/forum/src/Moderation/Internal/Pipeline/PersistHidePost.php';
    expect(MutationPlan::zone($path, [$path => 'Rechecks authorization while holding the row lock']))->toBe('security');
});

it('parses NUL status records without splitting spaces or shell characters', function (): void {
    expect(MutationPlan::parseDiff("A\0packages/core/src/A space.php\0M\0tests/a\n$.php\0"))
        ->toBe(['packages/core/src/A space.php', "tests/a\n$.php"]);
    expect(MutationPlan::parseDiff("D\0tests/RemovedTest.php\0"))->toBe(['tests/RemovedTest.php']);
    expect(fn () => MutationPlan::parseDiff("R100\0a\0b\0"))->toThrow(RuntimeException::class)
        ->and(MutationPlan::parseDiff(''))->toBe([]);
});

it('classifies every live source once, in the unit of the ownership catalogue that holds it', function (): void {
    $root = dirname(__DIR__, 3);
    $plan = new MutationPlan($root);
    $result = (new MutationRunner($root, $root.'/var/mutation'))->configCheck();
    // The retired metapackage (packages/full) left no unit behind; every unit has source and counts its own rows.
    expect(count($plan->inventory()))->toBe($result['files'])
        ->and(array_keys($result['packages']))->toEqualCanonicalizing(array_keys($plan->packages()))
        ->and(array_key_exists('full', $result['packages']))->toBeFalse()
        ->and(array_sum($result['packages']))->toBe($result['files']);
});

it('propagates source changes to dependent packages and full scopes for harness changes', function (): void {
    $plan = new MutationPlan(dirname(__DIR__, 3));
    $source = $plan->affected(['packages/poll/src/PollPlugin.php']);
    expect($source['poll']['full'])->toBeFalse()->and($source['poll']['files'])->toHaveCount(1);
    $core = $plan->affected(['packages/core/src/ChatomServiceProvider.php']);
    expect($core['attachments']['full'])->toBeTrue()->and($core['testkit']['full'])->toBeTrue();
    $mixed = $plan->affected(['packages/core/src/ChatomServiceProvider.php', 'packages/forum/src/ForumServiceProvider.php']);
    expect($mixed['forum']['full'])->toBeTrue();
    $tests = $plan->affected(['packages/core/tests/Unit/A.php']);
    expect($tests['core']['full'])->toBeTrue()->and($tests['webhooks']['full'])->toBeTrue();
    expect($plan->affected(['tests/Unit/A.php']))->toHaveCount(count($plan->packages()))
        ->and($plan->affected(['scripts/quality/pest-infection.php']))->toHaveCount(count($plan->packages()))
        ->and($plan->affected(['docs/index.md']))->toBe([]);
    expect($plan->affected(['packages/poll/src/Removed.php'])['poll']['full'])->toBeTrue();
    expect($plan->affected(['packages/core/config/chatom.php'])['core']['full'])->toBeTrue();
});

it('refuses unknown package zone mode and unavailable base', function (): void {
    $plan = new MutationPlan(dirname(__DIR__, 3));
    expect(fn () => $plan->plan('delivery'))->toThrow(RuntimeException::class)
        ->and(fn () => $plan->plan('core', 'bogus'))->toThrow(RuntimeException::class)
        ->and(fn () => $plan->plan('core', 'all', 'bogus'))->toThrow(RuntimeException::class)
        ->and(fn () => $plan->plan('core', 'all', 'pr'))->toThrow(RuntimeException::class)
        ->and(fn () => $plan->changedPaths('does-not-exist-p123'))->toThrow(ProcessFailedException::class);
});

it('allows declarations only when they have no callable bodies', function (): void {
    expect(MutationPlan::declarative('<?php declare(strict_types=1); namespace A; interface B { public function x(): int; }'))->toBeTrue()
        ->and(MutationPlan::declarative('<?php declare(strict_types=1); namespace A; class B { public function x(): int { return 1; } }'))->toBeFalse()
        ->and(MutationPlan::declarative('<?php declare(strict_types=1); namespace A; class B {} echo 1;'))->toBeFalse();
});

it('binds fingerprints to test source framework config and selected files', function (): void {
    $root = dirname(__DIR__, 3).'/var/mutation-plan-test-'.bin2hex(random_bytes(5));

    try {
        mkdir($root.'/packages/sample/src', 0777, true);
        mkdir($root.'/tests', 0777, true);
        file_put_contents($root.'/packages/sample/composer.json', json_encode(['name' => 'sample/pkg', 'extra' => ['chatom' => ['owns' => ['namespaces' => ['Sample\\'], 'paths' => ['packages/sample/src']]]]], JSON_THROW_ON_ERROR));
        file_put_contents($root.'/packages/sample/src/Foo.php', '<?php class Foo {}');
        file_put_contents($root.'/tests/A.php', '<?php // one');
        $plan = new MutationPlan($root);
        $first = $plan->fingerprint('sample', ['a']);
        file_put_contents($root.'/tests/A.php', '<?php // two');
        $second = $plan->fingerprint('sample', ['a']);
        file_put_contents($root.'/phpunit.xml', '<phpunit/>');
        expect($second)->not->toBe($first)
            ->and($plan->fingerprint('sample', ['a']))->not->toBe($second)
            ->and($plan->fingerprint('sample', ['b']))->not->toBe($plan->fingerprint('sample', ['a']));
        $before = $plan->fingerprint('sample');
        file_put_contents($root.'/tests/input.json', '{"case":1}');
        expect($plan->fingerprint('sample'))->not->toBe($before);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('includes root integration tests reached through dynamic helpers', function (): void {
    $root = dirname(__DIR__, 3).'/var/mutation-suite-test-'.bin2hex(random_bytes(5));

    try {
        mkdir($root.'/packages/sample/src', 0777, true);
        mkdir($root.'/tests/Integration', 0777, true);
        file_put_contents($root.'/packages/sample/composer.json', json_encode(['name' => 'sample/pkg', 'autoload' => ['psr-4' => ['Sample\\' => 'src/']], 'extra' => ['chatom' => ['owns' => ['namespaces' => ['Sample\\'], 'paths' => ['packages/sample/src']]]]], JSON_THROW_ON_ERROR));
        $test = $root.'/tests/Integration/IndirectTest.php';
        file_put_contents($test, '<?php it("checks a container-resolved driver", function (): void { expect(true)->toBeTrue(); });');
        $suites = (new MutationCoverage($root))->suites('sample');
        expect($suites[0]['tests'])->toContain($test);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('uses the merge base and produces an explicit empty docs-only PR plan', function (): void {
    $directory = dirname(__DIR__, 3).'/var/mutation-git-test-'.bin2hex(random_bytes(5));

    try {
        mkdir($directory, 0777, true);
        $git = static function (array $args) use ($directory): string {
            $process = new Process(['git', ...$args], $directory);
            $process->mustRun();

            return trim($process->getOutput());
        };
        $git(['init', '-q']);
        file_put_contents($directory.'/readme.md', 'first');
        $git(['add', 'readme.md']);
        $git(['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'commit', '-qm', 'base']);
        $base = $git(['rev-parse', 'HEAD']);
        file_put_contents($directory.'/readme.md', 'second');
        $git(['add', 'readme.md']);
        $git(['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', 'commit', '-qm', 'docs']);
        expect((new MutationPlan($directory))->changedPaths($base))->toBe(['readme.md']);
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});
