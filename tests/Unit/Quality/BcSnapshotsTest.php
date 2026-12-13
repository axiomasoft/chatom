<?php

declare(strict_types=1);

use ChatomTooling\Quality\BcSnapshots;
use Symfony\Component\Process\Exception\ProcessFailedException;

require_once dirname(__DIR__, 3).'/scripts/quality/BcSnapshots.php';

beforeEach(function (): void {
    $this->scratch = BcSnapshots::temporary();
});

afterEach(function (): void {
    BcSnapshots::remove($this->scratch);
});

function bcFixture(string $directory): string
{
    BcSnapshots::initialize($directory);
    BcSnapshots::writeJson($directory.'/composer.json', ['extra' => ['chatom' => ['packages' => ['core' => '1.0.0-rc.1', 'testkit' => '1.1.0', 'full' => '1.0.0']]]]);
    foreach (['core' => 'axiomasoft/chatom', 'testkit' => 'axiomasoft/chatom-testkit'] as $owner => $name) {
        mkdir($directory.'/packages/'.$owner.'/src', 0700, true);
        $namespace = $owner === 'core' ? 'FixtureCore' : 'FixtureTestkit';
        BcSnapshots::writeJson($directory.'/packages/'.$owner.'/composer.json', ['name' => $name, 'require' => $owner === 'testkit' ? ['axiomasoft/chatom' => 'self.version'] : ['php' => '^8.4'], 'autoload' => ['psr-4' => [$namespace.'\\' => 'src/']], 'scripts' => ['post-install-cmd' => 'false']]);
        file_put_contents($directory.'/packages/'.$owner.'/src/Foo.php', '<?php namespace '.$namespace.'; class Foo {}');
    }
    mkdir($directory.'/packages/core/resources/contracts', 0700, true);
    BcSnapshots::writeJson($directory.'/packages/core/resources/contracts/php-api.json', ['types' => ['FixtureCore\\Foo' => []]]);
    mkdir($directory.'/packages/full', 0700);
    BcSnapshots::writeJson($directory.'/packages/full/composer.json', ['name' => 'axiomasoft/chatom-full', 'type' => 'metapackage']);

    return BcSnapshots::commit($directory, 'first source');
}

it('archives owning sources and complete side dependencies with their own versions and refs', function (): void {
    $repository = $this->scratch.'/repository';
    mkdir($repository);
    $from = bcFixture($repository);
    BcSnapshots::writeJson($repository.'/composer.json', ['extra' => ['chatom' => ['packages' => ['core' => '1.0.0-rc.2', 'testkit' => '1.1.0', 'full' => '1.0.0']]]]);
    file_put_contents($repository.'/packages/core/src/Foo.php', '<?php namespace FixtureCore; class Foo { public function newMethod(): void {} }');
    $to = BcSnapshots::commit($repository, 'second source');
    $snapshots = new BcSnapshots($repository);
    $old = $snapshots->snapshot('testkit', $from, $this->scratch.'/old', false);
    $new = $snapshots->snapshot('testkit', $to, $this->scratch.'/new', false);
    expect($old['autoload'])->toBe(['psr-4' => ['FixtureTestkit\\' => 'src/']])
        ->and($old['classes'])->toBe(['FixtureTestkit\\Foo'])
        ->and($old['localPackages']['core']['version'])->toBe('1.0.0-rc.1')
        ->and($new['localPackages']['core']['version'])->toBe('1.0.0-rc.2')
        ->and($new['localPackages']['testkit']['version'])->toBe('1.1.0')
        ->and($old['localPackages']['core']['source'])->toBe($from)
        ->and($new['localPackages']['core']['source'])->toBe($to)
        ->and($old['localPackages']['core']['tree'])->not->toBe($new['localPackages']['core']['tree'])
        ->and(file_get_contents($this->scratch.'/old/.bc-deps/core/src/Foo.php'))->not->toContain('newMethod')
        ->and(file_get_contents($this->scratch.'/new/.bc-deps/core/src/Foo.php'))->toContain('newMethod');
    $composer = BcSnapshots::json($this->scratch.'/new/composer.json');
    expect($composer['require']['axiomasoft/chatom'])->toBe('self.version')
        ->and($composer['repositories'][0]['url'])->toBe('.bc-deps/*')
        ->and($composer['repositories'][0]['options']['symlink'])->toBeFalse()
        ->and($composer)->not->toHaveKey('scripts');
    BcSnapshots::initialize($this->scratch.'/old');
    $private = BcSnapshots::commit($this->scratch.'/old', 'private snapshot');
    expect(BcSnapshots::command(['git', 'show', $private.':.bc-deps/core/src/Foo.php'], $this->scratch.'/old'))->toContain('FixtureCore');
});

it('measures public manifests against real owning autoload and fails on missing exports', function (): void {
    $from = bcFixture($this->scratch);
    $snapshots = new BcSnapshots($this->scratch);
    $old = $snapshots->snapshot('core', $from, $this->scratch.'/snapshot', false);
    expect($old['publicClasses'])->toBe(1)->and($old['classes'])->toBe(['FixtureCore\\Foo']);
    BcSnapshots::writeJson($this->scratch.'/packages/core/resources/contracts/php-api.json', ['types' => ['FixtureCore\\Missing' => []]]);
    $to = BcSnapshots::commit($this->scratch, 'missing export');
    expect(fn (): array => $snapshots->snapshot('core', $to, $this->scratch.'/broken', false))->toThrow(RuntimeException::class, 'Public manifest');
});

it('preserves autoload files and includes a testkit with no public surface markers', function (): void {
    bcFixture($this->scratch);
    $composer = BcSnapshots::json($this->scratch.'/packages/testkit/composer.json');
    $composer['autoload']['files'] = ['src/functions.php'];
    BcSnapshots::writeJson($this->scratch.'/packages/testkit/composer.json', $composer);
    file_put_contents($this->scratch.'/packages/testkit/src/functions.php', '<?php namespace FixtureTestkit; function support(): void {}');
    $revision = BcSnapshots::commit($this->scratch, 'autoload files');
    $report = new BcSnapshots($this->scratch)->snapshot('testkit', $revision, $this->scratch.'/snapshot', false);
    expect($report['functions'])->toBe(['FixtureTestkit\\support'])
        ->and($report['autoload']['files'])->toBe(['src/functions.php']);
});

it('includes exact declared fixture exports outside src in the owning inventory', function (): void {
    bcFixture($this->scratch);
    $package = $this->scratch.'/packages/testkit';
    $composer = BcSnapshots::json($package.'/composer.json');
    $composer['autoload']['files'] = ['src/functions.php', 'src/global.php', 'fixtures/ConfigurationFixtures.php', 'fixtures/ViewerProjectionFixtures.php'];
    BcSnapshots::writeJson($package.'/composer.json', $composer);
    mkdir($package.'/fixtures');
    file_put_contents($package.'/src/functions.php', '<?php namespace FixtureTestkit; function support(): void {}');
    file_put_contents($package.'/src/global.php', '<?php if (! function_exists("globalSupport")) { function globalSupport(): void {} }');
    file_put_contents($package.'/fixtures/ConfigurationFixtures.php', '<?php function configureFixture(): void {}');
    file_put_contents($package.'/fixtures/ViewerProjectionFixtures.php', '<?php namespace FixtureTestkit; function viewerFixture(): void {}');
    file_put_contents($package.'/fixtures/Undeclared.php', '<?php function notAnExport(): void {}');
    $revision = BcSnapshots::commit($this->scratch, 'declared fixture exports');
    $report = new BcSnapshots($this->scratch)->snapshot('testkit', $revision, $this->scratch.'/snapshot', false);

    expect($report['functions'])->toBe(['FixtureTestkit\\support', 'FixtureTestkit\\viewerFixture', 'configureFixture', 'globalSupport'])
        ->and($report['declarations']['configureFixture'])->toBe('fixtures/ConfigurationFixtures.php')
        ->and($report['declarations']['FixtureTestkit\\viewerFixture'])->toBe('fixtures/ViewerProjectionFixtures.php')
        ->and($report['declarations'])->not->toHaveKey('notAnExport')
        ->and($report['autoload']['files'])->toBe($composer['autoload']['files']);
});

it('keeps public manifest completeness strict for classes in declared autoload files', function (): void {
    bcFixture($this->scratch);
    $package = $this->scratch.'/packages/core';
    $composer = BcSnapshots::json($package.'/composer.json');
    $composer['autoload']['files'] = ['fixtures/PublicFixture.php'];
    BcSnapshots::writeJson($package.'/composer.json', $composer);
    mkdir($package.'/fixtures');
    file_put_contents($package.'/fixtures/PublicFixture.php', '<?php namespace FixtureCore; class PublicFixture {}');
    $revision = BcSnapshots::commit($this->scratch, 'unlisted public fixture class');

    expect(fn (): array => new BcSnapshots($this->scratch)->snapshot('core', $revision, $this->scratch.'/snapshot', false))
        ->toThrow(RuntimeException::class, 'Owning public exports missing from public manifest');
});

it('rejects duplicate declarations in separate declared autoload files', function (): void {
    bcFixture($this->scratch);
    $package = $this->scratch.'/packages/testkit';
    $composer = BcSnapshots::json($package.'/composer.json');
    $composer['autoload']['files'] = ['fixtures/one.php', 'fixtures/two.php'];
    BcSnapshots::writeJson($package.'/composer.json', $composer);
    mkdir($package.'/fixtures');
    foreach (['one', 'two'] as $name) {
        file_put_contents($package.'/fixtures/'.$name.'.php', '<?php function duplicateFixture(): void {}');
    }

    expect(fn (): array => BcSnapshots::declarations($package))->toThrow(RuntimeException::class, 'Duplicate owning declaration');
});

it('refuses missing or foreign declared autoload files before treating them as owning exports', function (string $path): void {
    bcFixture($this->scratch);
    $package = $this->scratch.'/packages/testkit';
    mkdir($package.'/.bc-deps/core/src', 0700, true);
    copy($this->scratch.'/packages/core/src/Foo.php', $package.'/.bc-deps/core/src/Foo.php');
    $composer = BcSnapshots::json($package.'/composer.json');
    $composer['autoload']['files'] = [$path];
    BcSnapshots::writeJson($package.'/composer.json', $composer);

    expect(fn (): array => BcSnapshots::declarations($package))->toThrow(RuntimeException::class, 'owning autoload file');
})->with(['fixtures/missing.php', '../core/src/Foo.php', '.bc-deps/core/src/Foo.php']);

it('refuses dirty source and dependencies but keeps unrelated test work untouched', function (): void {
    bcFixture($this->scratch);
    $snapshots = new BcSnapshots($this->scratch);
    mkdir($this->scratch.'/packages/core/tests');
    file_put_contents($this->scratch.'/packages/core/tests/OwnerTest.php', '<?php // owner work');
    $snapshots->assertClean(['core', 'testkit']);
    file_put_contents($this->scratch.'/packages/core/src/Foo.php', '<?php // dirty');
    expect(fn () => $snapshots->assertClean(['core', 'testkit']))->toThrow(RuntimeException::class, 'Commit required');
    expect(file_get_contents($this->scratch.'/packages/core/tests/OwnerTest.php'))->toContain('owner work');
});

it('requires an explicit existing release tag and fails on invalid refs or packages', function (): void {
    $revision = bcFixture($this->scratch);
    $snapshots = new BcSnapshots($this->scratch);
    expect($snapshots->resolve('HEAD'))->toBe($revision)
        ->and(fn (): string => $snapshots->resolve('does-not-exist'))->toThrow(ProcessFailedException::class)
        ->and(fn () => $snapshots->requireTag('HEAD'))->toThrow(RuntimeException::class)
        ->and(fn () => $snapshots->requireTag('1.0.0-rc.1'))->toThrow(ProcessFailedException::class)
        ->and(fn () => $snapshots->requireTag('candidate/1.0.0-1'))->toThrow(ProcessFailedException::class)
        ->and(fn () => $snapshots->requireTag('candidate/1.0.0-0'))->toThrow(RuntimeException::class, 'explicit release tag')
        ->and(fn () => $snapshots->requireTag('candidate/main'))->toThrow(RuntimeException::class, 'explicit release tag')
        ->and(fn (): array => $snapshots->snapshot('unknown', $revision, $this->scratch.'/unknown', false))->toThrow(RuntimeException::class);
});

it('only excludes a proven Internal declaration and retains public Internal references and ambiguous messages', function (): void {
    $symbols = ['Fixture\\Internal\\Foo' => 'src/Internal/Foo.php', 'Fixture\\Foo' => 'src/Foo.php'];
    expect(BcSnapshots::internalDeclaration('Class Fixture\\Internal\\Foo has been deleted', $symbols))->toBeTrue()
        ->and(BcSnapshots::internalDeclaration('Parameter 0 of Fixture\\Internal\\Foo#send() changed name from x to y', $symbols))->toBeTrue()
        ->and(BcSnapshots::internalDeclaration('The parameter $x of Fixture\\Foo#send() changed from string to Fixture\\Internal\\Foo', $symbols))->toBeFalse()
        ->and(BcSnapshots::internalDeclaration('Class Other\\Internal\\Foo has been deleted', $symbols))->toBeFalse()
        ->and(BcSnapshots::internalDeclaration('Class Fixture\\Internal\\Foo referenced by public Fixture\\Foo', $symbols))->toBeFalse()
        ->and(BcSnapshots::internalDeclaration('Method send() of class Fixture\\Internal\\Foo became final', $symbols))->toBeTrue()
        ->and(BcSnapshots::internalDeclaration('Unknown declaration mentioning Fixture\\Internal\\Foo', $symbols))->toBeFalse();
});

it('uses exact escaped native XML patterns rather than substring waivers', function (): void {
    $line = '[BC] REMOVED: Class Fixture\\Internal\\Foo has been deleted';
    BcSnapshots::baseline($this->scratch, [$line]);
    $xml = new DOMDocument;
    $xml->load($this->scratch.'/.roave-backward-compatibility-check.xml');
    expect($xml->schemaValidate(dirname(__DIR__, 3).'/tools/bc-check/vendor/roave/backward-compatibility-check/Resources/schema.xsd'))->toBeTrue();
    $pattern = $xml->getElementsByTagName('ignored-regex')->item(0)->textContent;
    expect(preg_match($pattern, $line))->toBe(1)
        ->and(preg_match($pattern, $line.' extra'))->toBe(0)
        ->and(preg_match($pattern, '[BC] CHANGED: Public signature changed to Fixture\\Internal\\Foo'))->toBe(0);
});

it('ignores anonymous classes declared inside function-only autoload files', function (): void {
    bcFixture($this->scratch);
    $composer = BcSnapshots::json($this->scratch.'/packages/testkit/composer.json');
    $composer['autoload']['files'] = ['src/functions.php'];
    BcSnapshots::writeJson($this->scratch.'/packages/testkit/composer.json', $composer);
    file_put_contents($this->scratch.'/packages/testkit/src/functions.php', '<?php namespace FixtureTestkit; function support(): object { return new class {}; }');
    $revision = BcSnapshots::commit($this->scratch, 'anonymous class in function file');
    $report = new BcSnapshots($this->scratch)->snapshot('testkit', $revision, $this->scratch.'/snapshot', false);
    expect($report['classes'])->toBe(['FixtureTestkit\\Foo'])
        ->and($report['functions'])->toBe(['FixtureTestkit\\support']);
});

it('excludes classes carrying Packman Internal attribute from public manifest completeness', function (): void {
    bcFixture($this->scratch);
    file_put_contents(
        $this->scratch.'/packages/core/src/InternalBridge.php',
        "<?php\nnamespace FixtureCore;\nuse Packman\\Attributes\\Internal;\n#[Internal('Package wiring.')]\nfinal class InternalBridge {}\n",
    );
    $revision = BcSnapshots::commit($this->scratch, 'packman internal attribute');
    $report = new BcSnapshots($this->scratch)->snapshot('core', $revision, $this->scratch.'/snapshot', false);

    expect($report['publicClasses'])->toBe(1)
        ->and($report['internalClasses'])->toBe(['FixtureCore\\InternalBridge']);
});
