<?php

declare(strict_types=1);

use ChatomTooling\Quality\ZoneMap;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/scripts/quality/ZoneMap.php';

/** A small map: `kernel` is used by `shop`, which `checkout` uses in turn; `docs` is a data zone; `lint` always runs. */
function sampleZoneMap(): ZoneMap
{
    return new ZoneMap(
        zones: [
            'kernel' => ['src' => ['lib/kernel'], 'tests' => ['tests/Kernel'], 'uses' => []],
            'shop' => ['src' => ['lib/shop'], 'tests' => ['tests/Shop'], 'uses' => ['kernel']],
            'checkout' => ['src' => [], 'tests' => ['tests/Checkout', 'tests/Shop/Checkout'], 'uses' => ['shop']],
            'docs' => ['src' => ['docs'], 'tests' => ['tests/Docs'], 'uses' => []],
            'lint' => ['src' => ['*.md'], 'tests' => ['tests/Lint'], 'uses' => [], 'always' => true],
        ],
        database: ['tests/Shop'],
        global: ['tests/Pest.php', 'lib/*/composer.json'],
        ignore: ['plans'],
    );
}

it('selects the zone of a changed source file and every zone that uses it, directly or through another', function (): void {
    $selection = sampleZoneMap()->select(['lib/kernel/Boot.php']);

    expect($selection['zones'])->toBe(['kernel', 'shop', 'checkout', 'lint'])
        ->and($selection['reasons']['kernel'])->toBe('lib/kernel/Boot.php')
        ->and($selection['reasons']['shop'])->toBe('uses kernel')
        ->and($selection['reasons']['checkout'])->toBe('uses shop');
});

it('selects only the zone of a changed test file', function (): void {
    expect(sampleZoneMap()->select(['tests/Docs/GuideTest.php'])['zones'])->toBe(['docs', 'lint'])
        ->and(sampleZoneMap()->select(['tests/Checkout/PayTest.php'])['zones'])->toBe(['checkout', 'lint']);
});

it('lets the most specific path own a file: a directory carved out of its parent zone', function (): void {
    $map = sampleZoneMap();

    expect($map->zoneOfTest('tests/Shop/CartTest.php'))->toBe('shop')
        ->and($map->zoneOfTest('tests/Shop/Checkout/PayTest.php'))->toBe('checkout')
        ->and($map->zoneOfTest('tests/Shopping/CartTest.php'))->toBeNull();
});

it('selects both paths of a rename and a deleted file by its path', function (): void {
    // `git diff --no-renames` lists the old and the new path of a moved file.
    $selection = sampleZoneMap()->select(['lib/kernel/Old.php', 'lib/shop/New.php']);

    expect($selection['zones'])->toBe(['kernel', 'shop', 'checkout', 'lint'])
        ->and(sampleZoneMap()->select(['lib/shop/Removed.php'])['zones'])->toBe(['shop', 'checkout', 'lint']);
});

it('reports the harness and unknown paths instead of choosing tests for them', function (): void {
    $selection = sampleZoneMap()->select(['tests/Pest.php', 'lib/shop/composer.json', 'scripts/unknown.sh', 'plans/idea.txt', 'lib/shop/Cart.php']);

    expect($selection['harness'])->toBe(['tests/Pest.php', 'lib/shop/composer.json'])
        ->and($selection['unmapped'])->toBe(['scripts/unknown.sh'])
        ->and($selection['ignored'])->toBe(['plans/idea.txt'])
        ->and($selection['zones'])->toBe(['shop', 'checkout', 'lint']);
});

it('selects nothing when every changed path is ignored, and never because the map is empty', function (): void {
    expect(sampleZoneMap()->select(['plans/idea.txt'])['zones'])->toBe([])
        ->and(sampleZoneMap()->select([])['zones'])->toBe([]);
});

it('matches globs and tells the database slice of the tests', function (): void {
    $map = sampleZoneMap();

    expect($map->zoneOfSource('README.md'))->toBe('lint')
        ->and($map->isHarness('lib/anything/composer.json'))->toBeTrue()
        ->and($map->isDatabase('tests/Shop/CartTest.php'))->toBeTrue()
        ->and($map->isDatabase('tests/Kernel/BootTest.php'))->toBeFalse();
});

it('reads the real map', function (): void {
    $map = ZoneMap::load(dirname(__DIR__, 3));

    expect($map->zones)->toHaveKeys(['core', 'testkit', 'forum', 'integration', 'security', 'arch'])
        ->and($map->zoneOfTest('tests/Integration/Security/SecretNoLeakTest.php'))->toBe('security')
        ->and($map->zoneOfTest('packages/poll/tests/Feature/PollVoteRoundTripTest.php'))->toBe('poll')
        ->and($map->zoneOfSource('packages/core/modules/forum/src/ForumServiceProvider.php'))->toBe('forum');
});

/** @param list<string> $arguments */
function selectChanged(array $arguments): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/scripts/test-changed.php', '--dry-run', ...$arguments]);
    $process->run();

    return $process;
}

it('scripts/test-changed.php prints the selection and the commands of a change, and runs nothing with --dry-run', function (): void {
    $process = selectChanged(['--files=packages/core/modules/webhooks/src/Anything.php', '--quick']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('webhooks')->toContain('integration')
        ->and($process->getOutput())->toContain('--group=zone:integration')
        ->and($process->getOutput())->not->toContain('zone:arch');
});

it('scripts/test-changed.php exits 2 for the harness, for a file in no zone and for an unclassifiable change', function (): void {
    expect(selectChanged(['--files=tests/TestCase.php'])->getExitCode())->toBe(2)
        ->and(selectChanged(['--files=tests/Pest.php,tests/Unit/Support/ValuesTest.php'])->getExitCode())->toBe(2)
        ->and(selectChanged(['--files=unlisted-file.txt'])->getExitCode())->toBe(2);
});

it('scripts/test-changed.php says so when nothing is selected', function (): void {
    $process = selectChanged(['--files=plans/notes.md']);

    expect($process->getExitCode())->toBe(0)->and($process->getOutput())->toContain('Nothing to run');
});

it('scripts/test-changed.php refuses --db with a server engine and unknown engines', function (): void {
    expect(selectChanged(['--engine=pgsql', '--db', '--files=docs/a.md'])->getExitCode())->toBe(64)
        ->and(selectChanged(['--engine=oracle', '--files=docs/a.md'])->getExitCode())->toBe(64)
        ->and(selectChanged(['--db=sqlite', '--files=docs/a.md'])->getExitCode())->toBe(64);
});

it('scripts/test-changed.php adds the database slice of the selected zones on the server engines with --db', function (): void {
    $output = selectChanged(['--files=tests/Integration/Security/SecretNoLeakTest.php', '--quick', '--db=pgsql'])->getOutput();

    expect($output)->toContain('[pgsql] scripts/t pgsql --group=database:security')->not->toContain('mysql');
});

it('scripts/test-changed.php --db=auto adds pgsql only for a change to the database layer', function (): void {
    $migration = selectChanged(['--files=packages/core/database/migrations/any_migration.php', '--quick', '--db=auto'])->getOutput();
    $codeOnly = selectChanged(['--files=packages/core/modules/webhooks/src/Anything.php', '--quick', '--db=auto'])->getOutput();

    expect($migration)->toContain('the database layer changed')->toContain('[pgsql] scripts/t pgsql')->not->toContain('mysql')
        ->and($codeOnly)->toContain('server engines are not needed')->not->toContain('[pgsql]');
});
