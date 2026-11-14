<?php

declare(strict_types=1);

use ChatomTooling\Quality\MutationCoverage;
use Illuminate\Filesystem\Filesystem;

require_once dirname(__DIR__, 3).'/scripts/quality/MutationPlan.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationCoverage.php';

it('resolves a real PHPUnit class with a Pest display name and refuses an ambiguous class', function (): void {
    $root = dirname(__DIR__, 3);
    $fixture = sys_get_temp_dir().'/chatom-junit-class-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    foreach (['scripts/quality', 'tests/Integration/Outbox', 'packages/sample/src'] as $directory) {
        $files->ensureDirectoryExists($fixture.'/'.$directory, 0700);
    }

    try {
        symlink($root.'/vendor', $fixture.'/vendor');
        foreach (['pest-infection.php', 'mutation-autoload.php', 'mutation-bootstrap.php'] as $script) {
            copy($root.'/scripts/quality/'.$script, $fixture.'/scripts/quality/'.$script);
        }
        file_put_contents($fixture.'/packages/sample/composer.json', '{"name":"proof/sample","autoload-dev":{}}');
        file_put_contents($fixture.'/tests/Pest.php', '<?php');
        file_put_contents($fixture.'/packages/sample/src/Probe.php', '<?php function proof_probe(): int { return 42; }');
        file_put_contents($fixture.'/bootstrap.php', '<?php require __DIR__."/scripts/quality/mutation-bootstrap.php"; require __DIR__."/packages/sample/src/Probe.php";');
        $testFile = <<<'PHPTEST'
<?php
namespace Example\Tests\Audit;
final class AuditIntentTest extends \PHPUnit\Framework\TestCase
{
    public function test_it_executes_the_probe(): void { self::assertSame(42, proof_probe()); }
}
PHPTEST;
        $testPath = $fixture.'/tests/Integration/Outbox/AuditIntentTest.php';
        file_put_contents($testPath, $testFile);
        $coverage = new MutationCoverage($fixture);
        $part = $fixture.'/reports/root';
        $source = $fixture.'/packages/sample/src';
        $config = $coverage->config($part, [$fixture.'/tests'], [$source], $fixture.'/bootstrap.php');
        $coverage->runSuite($config, $fixture.'/tests', $part, $source);
        $document = new DOMDocument;
        expect($document->load($part.'/junit.xml', LIBXML_NONET))->toBeTrue();
        $case = new DOMXPath($document)->query('//testcase')->item(0);
        expect($case)->toBeInstanceOf(DOMElement::class)
            ->and($case->getAttribute('class'))->toBe('Example\\Tests\\Audit\\AuditIntentTest')
            ->and($case->getAttribute('file'))->not->toContain($testPath);

        $previous = getenv('CHATOM_MUTATION_TEST_DIRECTORY');
        putenv('CHATOM_MUTATION_TEST_DIRECTORY='.$fixture.'/tests');

        try {
            $coverage->merge([$part], $fixture.'/reports/merged', [$source], 'class-proof');
            $merged = new DOMDocument;
            expect($merged->load($fixture.'/reports/merged/junit.xml', LIBXML_NONET))->toBeTrue();
            $mapped = new DOMXPath($merged)->query('//testcase')->item(0);
            expect($mapped)->toBeInstanceOf(DOMElement::class)->and($mapped->getAttribute('file'))->toBe($testPath);
            $coverage->verify($fixture.'/reports/merged', 'class-proof');

            $files->ensureDirectoryExists($fixture.'/tests/Another');
            file_put_contents($fixture.'/tests/Another/AuditIntentTest.php', $testFile);
            expect(fn () => $coverage->merge([$part], $fixture.'/reports/ambiguous', [$source], 'ambiguous'))
                ->toThrow(RuntimeException::class, 'Ambiguous JUnit test class: Example\\Tests\\Audit\\AuditIntentTest');
        } finally {
            putenv($previous === false ? 'CHATOM_MUTATION_TEST_DIRECTORY' : 'CHATOM_MUTATION_TEST_DIRECTORY='.$previous);
        }
    } finally {
        $files->deleteDirectory($fixture);
    }
})->skip(! extension_loaded('pcov'), 'PCOV is unavailable')->group('database-free');
