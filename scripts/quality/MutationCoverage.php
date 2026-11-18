<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use Composer\Autoload\ClassLoader;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Filesystem\Filesystem;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\Clover;
use SebastianBergmann\CodeCoverage\Report\Xml\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Merger;
use Symfony\Component\Process\Process;

final class MutationCoverage
{
    /**
     * @param  string|null  $shared  directory that keeps the original run of the root suites for every package of one
     *                               source identity, so a `--package=all` run executes them once instead of once per package
     */
    public function __construct(private readonly string $root, private readonly ?string $shared = null) {}

    /** @param list<string> $tests
     * @param  list<string>  $sources
     */
    public function config(string $directory, array $tests, array $sources, ?string $bootstrap = null): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $phpunit = $document->appendChild($document->createElement('phpunit'));
        foreach (['bootstrap' => $bootstrap ?? $this->root.'/scripts/quality/mutation-bootstrap.php', 'failOnEmptyTestSuite' => 'true', 'failOnWarning' => 'true', 'failOnRisky' => 'true', 'cacheDirectory' => $directory.'/cache'] as $key => $value) {
            $phpunit->setAttribute($key, $value);
        }
        $suite = $phpunit->appendChild($document->createElement('testsuites'))->appendChild($document->createElement('testsuite'));
        $suite->setAttribute('name', 'Mutation');
        foreach ($tests as $test) {
            $suite->appendChild($document->createElement(is_dir($test) ? 'directory' : 'file'))->appendChild($document->createTextNode($test));
        }
        $include = $phpunit->appendChild($document->createElement('source'))->appendChild($document->createElement('include'));
        foreach ($sources as $source) {
            $include->appendChild($document->createElement(is_dir($source) ? 'directory' : 'file'))->appendChild($document->createTextNode($source));
        }
        $coverage = $phpunit->appendChild($document->createElement('coverage'));
        $coverage->setAttribute('includeUncoveredFiles', 'true');
        $php = $phpunit->appendChild($document->createElement('php'));
        foreach (['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'CHATOM_TEST_DESTRUCTIVE_OPT_IN' => '1', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            $env = $php->appendChild($document->createElement('env'));
            $env->setAttribute('name', $key);
            $env->setAttribute('value', $value);
            $env->setAttribute('force', 'true');
        }
        $this->directory($directory);
        $path = $directory.'/phpunit.xml';
        $document->save($path);

        return $path;
    }

    /** Preserve the root suite and source selection while allowing the coverage coordinator its own memory limit. */
    public function rootConfig(string $original, string $directory): string
    {
        $document = new DOMDocument;

        if (! $document->load($original, LIBXML_NONET) || ! $document->documentElement instanceof DOMElement) {
            throw new RuntimeException('Cannot read root PHPUnit configuration: '.$original);
        }
        $xpath = new DOMXPath($document);
        $settings = $xpath->query('/phpunit/php/ini[@name="memory_limit"]');

        if ($settings === false || $settings->length !== 1) {
            throw new RuntimeException('Expected exactly one root PHPUnit memory limit');
        }
        $setting = $settings->item(0);

        if (! $setting instanceof DOMElement || ! $setting->parentNode instanceof DOMElement) {
            throw new RuntimeException('Invalid root PHPUnit memory limit');
        }
        $setting->parentNode->removeChild($setting);
        $base = dirname($original);
        $absolute = static function (string $path) use ($base): string {
            $resolved = realpath(str_starts_with($path, '/') ? $path : $base.'/'.$path);

            if ($resolved === false) {
                throw new RuntimeException('Missing root PHPUnit configuration path: '.$path);
            }

            return $resolved;
        };
        $phpunit = $document->documentElement;
        $phpunit->setAttribute('bootstrap', $absolute($phpunit->getAttribute('bootstrap')));
        $schemaNamespace = 'http://www.w3.org/2001/XMLSchema-instance';
        $schema = $phpunit->getAttributeNS($schemaNamespace, 'noNamespaceSchemaLocation');

        if ($schema !== '') {
            $phpunit->setAttributeNS($schemaNamespace, 'xsi:noNamespaceSchemaLocation', $absolute($schema));
        }
        $paths = $xpath->query('/phpunit/testsuites//directory | /phpunit/testsuites//file | /phpunit/source//directory | /phpunit/source//file');

        if ($paths === false || $paths->length === 0) {
            throw new RuntimeException('Missing root PHPUnit tests or sources');
        }
        foreach ($paths as $path) {
            $path->nodeValue = $absolute(trim($path->textContent));
        }
        $this->directory($directory);
        $output = $directory.'/phpunit.xml';

        if ($document->save($output) === false) {
            throw new RuntimeException('Cannot write coverage PHPUnit configuration: '.$output);
        }

        return $output;
    }

    public function directory(string $path): void
    {
        if (! is_dir($path) && ! mkdir($path, 0777, true) && ! is_dir($path)) {
            throw new RuntimeException('Cannot create '.$path);
        }
    }

    /** @return list<array{tests: list<string>, testDirectory: string}> */
    public function suites(string $package): array
    {
        $plan = new MutationPlan($this->root);

        if (! isset($plan->packages()[$package])) {
            throw new RuntimeException('Unknown owning package: '.$package);
        }
        $tests = [];
        foreach (['Unit', 'Feature', 'Integration'] as $suite) {
            foreach (MutationPlan::phpFiles($this->root.'/tests/'.$suite) as $file) {
                if (! str_ends_with($file, 'Test.php')) {
                    continue;
                }
                // Container-resolved drivers and shared fixtures need not name the owner in the test.
                $tests[] = $file;
            }
        }
        $suites = $tests === [] ? [] : [['tests' => $tests, 'testDirectory' => $this->root.'/tests']];
        $own = $this->root.'/'.new MutationPlan($this->root)->unitDirectory($package).'/tests';

        if (MutationPlan::phpFiles($own) !== []) {
            $suites[] = ['tests' => [$own], 'testDirectory' => $own];
        }

        if ($suites === []) {
            throw new RuntimeException('Missing owning tests: '.$package);
        }

        return $suites;
    }

    public function collect(string $package, string $directory, string $fingerprint): void
    {
        $sources = [$this->root.'/'.new MutationPlan($this->root)->unitDirectory($package).'/src'];
        $parts = [];
        foreach ($this->suites($package) as $index => $suite) {
            if ($this->shared !== null && $suite['testDirectory'] === $this->root.'/tests') {
                $parts[] = $this->sharedRootSuite($suite['tests']);

                continue;
            }
            $part = $directory.'/suite-'.$index;
            $config = $this->config($part, $suite['tests'], $sources);
            $this->runSuite($config, $suite['testDirectory'], $part);
            $parts[] = $part;
        }
        $this->merge($parts, $directory, $sources, $fingerprint);
    }

    /**
     * The root suites run against the source of every package at once. Their serialized coverage is the same for each
     * package (the include list only filters it), so the run is kept under the identity of the whole source tree and
     * reused after its report hashes match.
     *
     * @param  list<string>  $tests
     */
    private function sharedRootSuite(array $tests): string
    {
        $identity = new MutationPlan($this->root)->fingerprint('root-suites');
        $part = $this->shared.'/'.$identity;
        $receipt = $part.'/receipt.json';

        if (is_file($receipt)) {
            $known = MutationPlan::json($receipt);

            if (($known['fingerprint'] ?? '') === $identity && ($known['hashes'] ?? []) === $this->sharedHashes($part)) {
                return $part;
            }
        }
        // Reports of an older source identity cannot be reused.
        foreach (glob($this->shared.'/*', GLOB_ONLYDIR) ?: [] as $stale) {
            (new Filesystem)->deleteDirectory($stale);
        }
        $sources = [];
        $plan = new MutationPlan($this->root);
        foreach (array_keys($plan->packages()) as $owner) {
            $source = $this->root.'/'.$plan->unitDirectory($owner).'/src';

            if (is_dir($source)) {
                $sources[] = $source;
            }
        }
        $this->runSuite($this->config($part, $tests, $sources), $this->root.'/tests', $part);
        file_put_contents($receipt, json_encode(['fingerprint' => $identity, 'hashes' => $this->sharedHashes($part)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $part;
    }

    /** @return array<string, string> */
    private function sharedHashes(string $part): array
    {
        $hashes = [];
        foreach (['coverage.php', 'junit.xml'] as $file) {
            $hashes[$file] = is_file($part.'/'.$file) ? hash_file('sha256', $part.'/'.$file) : '';
        }

        return $hashes;
    }

    public function runSuite(string $config, string $testDirectory, string $directory, ?string $sourceDirectory = null, int $workers = 1): void
    {
        if ($workers < 1) {
            throw new RuntimeException('Coverage worker count must be positive');
        }
        file_put_contents($directory.'/test-root.txt', dirname($testDirectory));
        // Parallel report merging holds several per-test hit maps in the coordinator.
        // Workers retain their separate 2 GiB limit below.
        $command = [PHP_BINARY, '-d', 'memory_limit='.($workers > 1 ? '6G' : '2G'), '-d', 'pcov.enabled=1', '-d', 'pcov.directory='.($sourceDirectory ?? $this->root.'/packages'), $this->root.'/scripts/quality/pest-infection.php', '--configuration='.$config, '--coverage-php='.$directory.'/coverage.php', '--log-junit='.$directory.'/junit.xml', '--colors=never'];

        if ($workers > 1) {
            $command[] = '--chatom-parallel-coverage';
            $command[] = '--parallel';
            $command[] = '--processes='.$workers;
            $command[] = '--passthru-php='.implode(' ', array_map(escapeshellarg(...), ['-d', 'memory_limit=2G', '-d', 'pcov.enabled=1', '-d', 'pcov.directory='.($sourceDirectory ?? $this->root.'/packages'), '-d', 'auto_prepend_file='.$this->root.'/scripts/quality/mutation-autoload.php']));
        }
        $process = new Process($command, $this->root, ['CHATOM_MUTATION_TEST_DIRECTORY' => $testDirectory, 'XDEBUG_MODE' => 'off'], timeout: null);
        $process->run();
        file_put_contents($directory.'/original-suite.log', $process->getOutput().$process->getErrorOutput());

        if (! $process->isSuccessful()) {
            // CI keeps no copy of the log, so the message carries what failed (the failing tests and the summary).
            $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput().$process->getErrorOutput());
            $failed = array_values(array_filter(explode("\n", $output), static fn (string $line): bool => preg_match('/^\s*(FAILED|⨯|Tests:)\b/u', $line) === 1));

            // A run that ends without a failed test (a fatal error, memory, a killed worker) shows the end of its output.
            $shown = $failed === [] ? array_slice(array_values(array_filter(explode("\n", trim($output)))), -25) : array_slice($failed, 0, 30);

            throw new RuntimeException('Original suite failed ('.$process->getExitCode().'): '.$directory.'/original-suite.log'.($shown === [] ? '' : "\n".implode("\n", $shown)));
        }
    }

    /** @param list<string> $parts
     * @param  list<string>  $sources
     */
    public function merge(array $parts, string $directory, array $sources, string $fingerprint): void
    {
        require_once $this->root.'/scripts/quality/mutation-autoload.php';
        $this->directory($directory);
        $merged = null;
        $junit = new DOMDocument('1.0', 'UTF-8');
        $root = $junit->appendChild($junit->createElement('testsuites'));
        $testCount = 0;
        $testClassMaps = [];
        foreach ($parts as $part) {
            if (! is_file($part.'/coverage.php') || ! is_file($part.'/junit.xml')) {
                throw new RuntimeException('Missing serialized coverage/JUnit: '.$part);
            }
            // Only load reports generated in this private run after a successful original suite.
            $coverage = require $part.'/coverage.php';

            if (is_array($coverage) && isset($coverage['codeCoverage'], $coverage['basePath'])) {
                // PHPUnit 13 serializes paths relative to each report's own common source directory.
                // Root and package reports have different bases; normalize before merging their file keys.
                foreach ($coverage['codeCoverage']->coveredFiles() as $file) {
                    $absolute = $coverage['basePath'].'/'.$file;

                    if (! str_starts_with($absolute, $this->root.'/')) {
                        throw new RuntimeException('Coverage source is outside the repository: '.$absolute);
                    }

                    $coverage['codeCoverage']->renameFile($file, substr($absolute, strlen($this->root) + 1));
                }
                $coverage['basePath'] = $this->root;

                if ($merged === null) {
                    // Retain the library's PHP/driver/Git compatibility checks and build metadata.
                    $merged = (new Merger)->merge(array_map(static fn (string $path): string => $path.'/coverage.php', $parts));
                    $merged['codeCoverage'] = $coverage['codeCoverage'];
                    $merged['basePath'] = $this->root;
                } elseif (is_array($merged)) {
                    $merged['codeCoverage']->merge($coverage['codeCoverage']);
                } else {
                    throw new RuntimeException('Cannot merge different coverage serialization formats');
                }
            } elseif (! $coverage instanceof CodeCoverage) {
                throw new RuntimeException('Invalid CodeCoverage object');
            } else {
                $coverage->getData();

                if ($merged === null) {
                    $merged = $coverage;
                } else {
                    $merged->merge($coverage);
                }
            }
            $input = new DOMDocument;

            if (! $input->load($part.'/junit.xml', LIBXML_NONET)) {
                throw new RuntimeException('Malformed JUnit');
            }
            $xpath = new DOMXPath($input);
            $testRoot = is_file($part.'/test-root.txt')
                ? trim((string) file_get_contents($part.'/test-root.txt'))
                : (is_dir($this->root.'/packages/'.basename($part).'/tests') ? $this->root.'/packages/'.basename($part) : $this->root);
            $testIds = is_array($coverage) ? array_keys($coverage['testResults']) : array_keys($coverage->getTests());
            $classes = [];
            foreach ($testIds as $testId) {
                $class = explode('::', $testId, 2)[0];
                $classes[str_starts_with($class, 'P\\') ? substr($class, 2) : $class] = $class;
            }
            foreach ($xpath->query('//testsuite[@file] | //testcase[@file]') as $node) {
                $attribute = $node->tagName === 'testsuite' ? 'name' : 'class';
                $name = $node->getAttribute($attribute);
                $path = explode('::', $node->getAttribute('file'), 2)[0];
                // Shared vendors make Pest report paths relative to the vendor owner's checkout.
                $autoload = realpath($this->root.'/vendor/autoload.php');
                $vendorRelative = $autoload === false ? false : realpath(dirname($autoload, 2).'/'.$path);

                if (! str_starts_with($path, '/') && $vendorRelative !== false
                    && str_starts_with($vendorRelative, $testRoot.'/') && is_file($vendorRelative)) {
                    $path = $vendorRelative;
                }
                // Pest writes the path relative to the working directory (the repository root) when it lives under it.
                $path = str_starts_with($path, '/') ? $path : (is_file($this->root.'/'.$path) ? $this->root.'/'.$path : $testRoot.'/'.$path);

                if (! is_file($path) && isset($classes[$name])) {
                    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                        $candidate = $loader->findFile($classes[$name]);

                        if (is_string($candidate) && is_file($candidate)) {
                            $path = $candidate;

                            break;
                        }
                    }
                }

                if (! is_file($path) && isset($classes[$name])) {
                    $testClassMaps[$testRoot] ??= $this->testClassPaths($testRoot);
                    $candidates = $testClassMaps[$testRoot][$classes[$name]] ?? [];

                    if (count($candidates) > 1) {
                        throw new RuntimeException('Ambiguous JUnit test class: '.$classes[$name]);
                    }

                    if (count($candidates) === 1) {
                        $path = $candidates[0];
                    }
                }

                if (! is_file($path)) {
                    throw new RuntimeException('JUnit test file is missing: '.$path);
                }
                $node->setAttribute('file', $path);

                // Pest prints friendly names; restore only names proven by the coverage test IDs.
                if (isset($classes[$name])) {
                    $node->setAttribute($attribute, $classes[$name]);
                }
            }
            foreach ($xpath->query('//testcase') as $case) {
                if (! $case instanceof DOMElement || ! $case->hasAttribute('file') || $case->getAttribute('file') === '' || $xpath->query('./failure|./error', $case)->length !== 0) {
                    throw new RuntimeException('Failed/unmapped original JUnit testcase');
                }
                $testCount++;
            }
            foreach ($input->documentElement->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $root->appendChild($junit->importNode($child, true));
                }
            }
        }

        if ($merged === null || $testCount === 0) {
            throw new RuntimeException('Empty original coverage suite');
        }
        $coveredFiles = is_array($merged)
            ? array_map(static fn (string $path): string => $merged['basePath'].'/'.$path, array_keys($merged['codeCoverage']->lineCoverage()))
            : array_keys($merged->getData()->lineCoverage());
        foreach ($sources as $source) {
            foreach (is_dir($source) ? MutationPlan::phpFiles($source) : [$source] as $file) {
                if (! in_array(realpath($file), $coveredFiles, true) && ! MutationPlan::declarative(file_get_contents($file))) {
                    throw new RuntimeException('Missing executable source coverage: '.$file);
                }
            }
        }

        if (is_array($merged)) {
            $report = \SebastianBergmann\CodeCoverage\Report\Facade::fromSerializedData($merged);
            $report->renderXml($directory.'/coverage-xml');
            $report->renderClover($directory.'/clover.xml');
        } else {
            (new Facade)->process($directory.'/coverage-xml', $merged->getReport(), $merged->getTests());
            (new Clover)->process($merged, $directory.'/clover.xml');
        }
        $junit->save($directory.'/junit.xml');
        $identity = ['fingerprint' => $fingerprint, 'initialSuiteExit' => 0, 'tests' => $testCount, 'parts' => count($parts), 'reports' => $this->hashes($directory)];
        file_put_contents($directory.'/identity.json', json_encode($identity, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, list<string>> */
    private function testClassPaths(string $testRoot): array
    {
        $directories = [$testRoot.'/tests'];

        if ($testRoot === $this->root) {
            foreach (glob($this->root.'/packages/*/tests', GLOB_ONLYDIR) ?: [] as $directory) {
                $directories[] = $directory;
            }
        }
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $classes = [];
        foreach ($directories as $directory) {
            foreach (MutationPlan::phpFiles($directory) as $file) {
                if (! str_ends_with($file, 'Test.php')) {
                    continue;
                }
                $nodes = new NodeTraverser(new NameResolver)->traverse($parser->parse(file_get_contents($file)) ?? []);
                foreach ($finder->findInstanceOf($nodes, Class_::class) as $class) {
                    if ($class->namespacedName !== null) {
                        $classes[$class->namespacedName->toString()][] = $file;
                    }
                }
            }
        }

        return $classes;
    }

    /** @return array<string, string> */
    private function hashes(string $directory): array
    {
        $hashes = [];
        $files = [$directory.'/junit.xml'];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/coverage-xml')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'xml') {
                $files[] = $file->getPathname();
            }
        }
        foreach ($files as $file) {
            $hashes[substr($file, strlen($directory) + 1)] = hash_file('sha256', $file);
        }
        ksort($hashes);

        return $hashes;
    }

    public function verify(string $directory, string $fingerprint): void
    {
        $identity = MutationPlan::json($directory.'/identity.json');

        if (($identity['fingerprint'] ?? '') !== $fingerprint || ($identity['initialSuiteExit'] ?? null) !== 0 || ! is_file($directory.'/coverage-xml/index.xml') || ! is_file($directory.'/junit.xml') || ($identity['reports'] ?? []) !== $this->hashes($directory)) {
            throw new RuntimeException('Missing/stale coverage fingerprint or reports');
        }
    }
}
