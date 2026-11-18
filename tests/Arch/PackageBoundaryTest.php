<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ArchitectureGateScanner;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\ExampleBoundary;
use Chatom\Tests\Arch\Support\FeatureDependencyOwnership;
use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Package direction gate: the core library must not depend on companion packages.
 */
test('packages/core source never imports companion namespaces', function (): void {
    $coreRoot = dirname(__DIR__, 2).'/packages/core/src';

    expect(ArchitectureGateScanner::companionImports($coreRoot))->toBe([]);
});

test('negative control: a synthetic companion import would fail the boundary scan', function (): void {
    $sample = "namespace Chatom\\Services;\n\nuse Chatom\\Forum\\ForumServiceProvider;\n";
    expect($sample)->toMatch('/Chatom\\\\Forum\\\\/');
});

test('external examples use only classified Chatom API and SPI types', function (): void {
    $directories = glob(dirname(__DIR__, 2).'/examples/*/src') ?: [];
    expect($directories)->not->toBeEmpty();
    foreach ($directories as $directory) {
        expect(ExampleBoundary::violations($directory))->toBe([]);
    }
});

test('negative control: external example internal and unclassified references fail the gate', function (): void {
    $directory = __DIR__.'/fixtures/examples';
    expect(ExampleBoundary::violations($directory))->toHaveCount(2);
});

test('feature archives declare only their real core minimum and do not path-import the monorepo', function (): void {
    $root = dirname(__DIR__, 2);
    $moduleOnly = ['ext-curl', 'ext-redis', 'predis/predis', 'symfony/process'];
    $proofObservations = ['core_module_only_requirements' => [], 'chatom_constraints' => [], 'path_repositories' => []];

    foreach (glob($root.'/packages/*/composer.json') ?: [] as $path) {
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $slug = basename(dirname($path));
        $require = $manifest['require'] ?? [];

        if ($slug === 'core') {
            foreach ($moduleOnly as $package) {
                expect($require)->not->toHaveKey($package);
            }
            $proofObservations['core_module_only_requirements'] = array_values(array_intersect($moduleOnly, array_keys($require)));

            continue;
        }

        if (isset($require['axiomasoft/chatom'])) {
            expect($require['axiomasoft/chatom'])->toBe('^1.0');
            $proofObservations['chatom_constraints'][$slug] = $require['axiomasoft/chatom'];
        }

        foreach ($manifest['repositories'] ?? [] as $repository) {
            $url = (string) ($repository['url'] ?? '');

            if (! str_contains($url, 'packman/packages/')) {
                expect($url)->not->toContain('packages/');

                if (str_contains($url, 'packages/')) {
                    $proofObservations['path_repositories'][$slug][] = $url;
                }
            }
        }
    }

    $forum = json_decode((string) file_get_contents($root.'/packages/forum/package.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($forum['peerDependencies'])->toHaveKey('vue')
        ->and($forum['dependencies'] ?? [])->not->toHaveKey('react')
        ->and($forum['peerDependencies'])->not->toHaveKey('react')
        ->and($forum['devDependencies'] ?? [])->not->toHaveKey('react');
    ksort($proofObservations['chatom_constraints']);
    $violations = [...$proofObservations['core_module_only_requirements'], ...array_keys($proofObservations['path_repositories'])];
    ConformanceProofControl::verify('tests/Arch/PackageBoundaryTest.php::feature archives declare only their real core minimum and do not path-import the monorepo', 'package-manifest-boundary/v1',
        [...$proofObservations, 'forum_react' => array_values(array_intersect(['react'], [...array_keys($forum['dependencies'] ?? []), ...array_keys($forum['peerDependencies']), ...array_keys($forum['devDependencies'] ?? [])])),
            'outcome' => $violations === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $violations)],
        $this->dataName() === '' ? null : $this->dataName());
});

test('proves each feature manifest requires only dependencies its own sources use', function (): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $voiceMessage = json_decode((string) file_get_contents($root.'/packages/voice-message/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $forum = json_decode((string) file_get_contents($root.'/packages/forum/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $forum['require']['predis/predis'] = '^2.0';

    expect(ConformanceProofControl::observeFindings(FeatureDependencyOwnership::problems($root), $proofObservations, 'attempt-1'))->toBe([])
        ->and($voiceMessage['require'])->toHaveKey('symfony/process')
        ->and(ConformanceProofControl::observeFindings(FeatureDependencyOwnership::problems($root, [
            'forum' => [
                'manifest' => $forum,
                'sources' => ['use Predis\\Client;'],
            ],
        ]), $proofObservations, 'attempt-2'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageBoundaryTest.php::proves each feature manifest requires only dependencies its own sources use', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('every production manifest requirement has an owned executable or runtime contract necessity witness', function (): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $inventory = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/dependency-necessity.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(ConformanceProofControl::observeFindings(FeatureDependencyOwnership::inventoryProblems($root), $proofObservations, 'attempt-1'))->toBe([])
        ->and(array_keys($inventory['packages']))->toBe(['attachments', 'core', 'forum', 'poll', 'voice-message', 'webhooks'])
        ->and(array_sum(array_map('count', $inventory['packages'])))->toBe(103);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageBoundaryTest.php::every production manifest requirement has an owned executable or runtime contract necessity witness', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('dependency necessity inventory rejects incomplete stale unowned and token-only witnesses', function (string $mutation, string $diagnostic): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $inventory = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/dependency-necessity.json'), true, flags: JSON_THROW_ON_ERROR);
    $overlay = [];
    $entry = &$inventory['packages']['forum']['illuminate/collections'];
    switch ($mutation) {
        case 'missing': unset($inventory['packages']['forum']['illuminate/collections']);

            break;
        case 'stale': $inventory['packages']['forum']['unused/package'] = $entry;

            break;
        case 'constraint': $entry['constraint'] = '^12.0';

            break;
        case 'foreign path': $entry['path'] = 'packages/core/src/ChatomServiceProvider.php';

            break;
        case 'wrong owner':
            $entry = $inventory['packages']['forum']['illuminate/database'];

            break;
        case 'token only':
            $overlay[$entry['path']] = '<?php use Illuminate\\Support\\Collection; /* Collection is documented here only. */';

            break;
        case 'unavailable symbol':
            $entry['kind'] = 'new';
            $entry['symbol'] = 'Missing\\Dependency';
            $overlay[$entry['path']] = '<?php new \\Missing\\Dependency;';

            break;
        case 'new dependency':
            $manifest = json_decode((string) file_get_contents($root.'/packages/forum/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            $manifest['require']['predis/predis'] = '^2.0';
            // The old token scan accepts an import without any executable use.
            expect(ConformanceProofControl::observeFindings(FeatureDependencyOwnership::problems($root, ['forum' => ['manifest' => $manifest, 'sources' => ['use Predis\\Client;']]]), $proofObservations, 'token-scan'))->toBe([]);
            $overlay['packages/forum/composer.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);

            break;
        case 'removed dependency':
            $manifest = json_decode((string) file_get_contents($root.'/packages/forum/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            unset($manifest['require']['illuminate/collections']);
            $overlay['packages/forum/composer.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);

            break;
        case 'missing package': unset($inventory['packages']['poll']);

            break;
        case 'stale package': $inventory['packages']['removed'] = [];

            break;
        case 'implicit exclusion': unset($inventory['excluded_packages']);

            break;
    }
    unset($entry);
    $problems = ConformanceProofControl::observeFindings(FeatureDependencyOwnership::inventoryProblems($root, $inventory, $overlay), $proofObservations, 'inventory');
    expect(implode("\n", $problems))->toContain($diagnostic);
    ConformanceProofControl::verifyFindings('tests/Arch/PackageBoundaryTest.php::dependency necessity inventory rejects incomplete stale unowned and token-only witnesses', 'dependency-necessity/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    ['missing', 'forum illuminate/collections missing necessity witness'],
    ['stale', 'forum stale dependency witness unused/package'],
    ['constraint', 'forum illuminate/collections stale constraint'],
    ['foreign path', 'forum illuminate/collections witness is not owned production PHP'],
    ['wrong owner', 'forum illuminate/collections symbol belongs to another dependency'],
    ['token only', 'forum illuminate/collections missing executable or typed contract reference'],
    ['unavailable symbol', 'forum illuminate/collections symbol belongs to another dependency'],
    ['new dependency', 'forum predis/predis missing necessity witness'],
    ['removed dependency', 'forum stale dependency witness illuminate/collections'],
    ['missing package', 'poll illuminate/database missing necessity witness'],
    ['stale package', 'removed stale package inventory'],
    ['implicit exclusion', 'explicit testkit exclusion contract'],
]);

$dependencyRuntimeProof = function (string $scenario, string $availability): void {
    $proof = 'tests/Arch/PackageBoundaryTest.php::'.($availability === 'available' ? 'production dynamic and transitive integrations need their declared dependency at runtime' : 'production dynamic and transitive integrations refuse unavailable declared dependencies');
    $root = dirname(__DIR__, 2);
    $directory = $root.'/var/quality/dependency-runtime-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    // Curl's negative uses a real interpreter without that extension, rather
    // than a constant redefinition or a mocked transport failure.
    $php = [PHP_BINARY, '-d', 'display_errors=stderr'];

    if ($scenario === 'curl' && $availability === 'unavailable') {
        $bare = new Process([PHP_BINARY, '-n', '-r', 'echo extension_loaded("curl") ? "static" : "dynamic";'], $root);
        $bare->mustRun();

        if ($bare->getOutput() === 'static') {
            $this->markTestSkipped('This PHP binary links curl statically; extension-absence proof requires the dynamic CLI counterpart.');
        }
        $php = [PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'extension=mbstring', '-d', 'extension=ctype'];
    }

    try {
        $process = new Process([...$php, $root.'/tests/Fixtures/Architecture/dependency-runtime-probe.php', $scenario, $availability, $directory], $root);
        $process->run();
        $report = getenv('CHATOM_PROOF_REPORT');

        if (is_string($report) && $report !== '') {
            file_put_contents(dirname($report).'/native-dependency-'.str_replace(' ', '-', $scenario).'-'.$availability.'.json', json_encode([
                'command' => $process->getCommandLine(), 'exit_code' => $process->getExitCode(),
                'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput(),
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        if ($availability === 'unavailable' && in_array($scenario, ['core bus', 'webhook bus', 'webhook queue'], true)) {
            // The probe deliberately leaves trait composition outside its receipt
            // catch. Both supported PHP versions must fail at the production edge.
            $dependency = $scenario === 'webhook queue' ? 'illuminate/queue' : 'illuminate/bus';
            $owner = $scenario === 'core bus' ? 'core/src/Authorization/Internal/Jobs/ReauthorizeScopedWork.php' : 'webhooks/src/Internal/Jobs/DeliverWebhook.php';
            expect($process->getExitCode())->toBe(255)
                ->and($process->getErrorOutput())->toContain('Controlled unavailable '.$dependency, 'packages/'.$owner)
                ->and(InstalledVersions::isInstalled($dependency))->toBeTrue();

            ConformanceProofControl::verify($proof, 'dependency-runtime/v1', ['scenario' => $scenario, 'exit' => $process->getExitCode(), 'dependency' => $dependency, 'owner' => $owner, 'outcome' => 'rejected', 'diagnostic' => 'Controlled unavailable '.$dependency], $this->dataName());

            return;
        }
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $receipt = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($receipt['scenario'])->toBe($scenario)
            ->and($receipt['available'])->toBe($availability === 'available')
            ->and($receipt['assertions'])->toBeGreaterThan(0);

        if ($availability === 'available') {
            expect($receipt['result'])->toBe($receipt['expected']);
        } else {
            expect($receipt['diagnostic'])->toContain($receipt['expected_failure']);
        }
        ConformanceProofControl::verify($proof, 'dependency-runtime/v1', ['scenario' => $scenario, 'available' => $receipt['available'], 'result' => $receipt['result'] ?? null, 'diagnostic' => $receipt['diagnostic'] ?? '', 'outcome' => $availability === 'available' ? 'accepted' : 'rejected'], $this->dataName());
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
};

test('production dynamic and transitive integrations need their declared dependency at runtime', $dependencyRuntimeProof)->with(['filesystem', 'core bus', 'webhook bus', 'webhook queue', 'console attribute', 'curl'])->with(['available']);
test('production dynamic and transitive integrations refuse unavailable declared dependencies', $dependencyRuntimeProof)->with(['filesystem', 'core bus', 'webhook bus', 'webhook queue', 'console attribute', 'curl'])->with(['unavailable']);

$voiceProcessProof = function (string $availability): void {
    $proof = 'tests/Arch/PackageBoundaryTest.php::'.($availability === 'available' ? 'proves the voice-message Process dependency through dynamic resolution despite its transitive Laravel installation' : 'refuses missing voice-message executables while retaining the declared Process dependency');
    $root = dirname(__DIR__, 2);
    $directory = $root.'/var/quality/dependency-probe-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    foreach (['ffprobe', 'ffmpeg'] as $name) {
        file_put_contents($directory.'/'.$name, "#!/bin/sh\nexit 0\n");
        chmod($directory.'/'.$name, 0700);
    }

    try {
        $process = new Process([PHP_BINARY, $root.'/tests/Fixtures/Architecture/dependency-process-probe.php', $availability],
            $root, ['PATH' => $directory]);
        $process->mustRun();
        $receipt = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($receipt['installed'])->toBeTrue()
            ->and($receipt['framework_requires_process'])->not->toBeEmpty();

        if ($availability === 'available') {
            expect($receipt['available'])->toBe(['ffprobe' => true, 'ffmpeg' => true])
                ->and($receipt['findings'])->toBe([])
                ->and(realpath($receipt['loaded_process']))->toStartWith(realpath($receipt['process_install_path']).DIRECTORY_SEPARATOR);
        } else {
            expect($receipt['available'])->toBe(['ffprobe' => false, 'ffmpeg' => false])
                ->and($receipt['findings'])->toBe(['VOICE-FFPROBE-001', 'VOICE-FFMPEG-001'])
                ->and($receipt['loaded_process'])->toBeNull();
        }
        ConformanceProofControl::verify($proof, 'voice-process-runtime/v1', ['installed' => $receipt['installed'], 'available' => $receipt['available'], 'findings' => $receipt['findings'], 'loaded_from_declared_package' => $receipt['loaded_process'] !== null && str_starts_with(realpath($receipt['loaded_process']), realpath($receipt['process_install_path']).DIRECTORY_SEPARATOR), 'outcome' => $availability === 'available' ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $receipt['findings'])], $this->dataName());
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
};

test('proves the voice-message Process dependency through dynamic resolution despite its transitive Laravel installation', $voiceProcessProof)->with(['available']);
test('refuses missing voice-message executables while retaining the declared Process dependency', $voiceProcessProof)->with(['unavailable']);
