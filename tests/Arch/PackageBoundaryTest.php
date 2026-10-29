<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ArchitectureGateScanner;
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

    foreach (glob($root.'/packages/*/composer.json') ?: [] as $path) {
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $slug = basename(dirname($path));
        $require = $manifest['require'] ?? [];

        if ($slug === 'core') {
            foreach ($moduleOnly as $package) {
                expect($require)->not->toHaveKey($package);
            }

            continue;
        }

        if (isset($require['axiomasoft/chatom'])) {
            expect($require['axiomasoft/chatom'])->toBe('^1.0');
        }

        foreach ($manifest['repositories'] ?? [] as $repository) {
            expect((string) ($repository['url'] ?? ''))->not->toContain('packages/');
        }
    }

    $forum = json_decode((string) file_get_contents($root.'/packages/forum/package.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($forum['peerDependencies'])->toHaveKey('vue')
        ->and($forum['dependencies'] ?? [])->not->toHaveKey('react')
        ->and($forum['peerDependencies'])->not->toHaveKey('react')
        ->and($forum['devDependencies'] ?? [])->not->toHaveKey('react');
});

test('proves each feature manifest requires only dependencies its own sources use', function (): void {
    $root = dirname(__DIR__, 2);
    $voiceMessage = json_decode((string) file_get_contents($root.'/packages/voice-message/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $forum = json_decode((string) file_get_contents($root.'/packages/forum/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $forum['require']['predis/predis'] = '^2.0';

    expect(FeatureDependencyOwnership::problems($root))->toBe([])
        ->and($voiceMessage['require'])->toHaveKey('symfony/process')
        ->and(FeatureDependencyOwnership::problems($root, [
            'forum' => [
                'manifest' => $forum,
                'sources' => ['use Predis\\Client;'],
            ],
        ]))->toBe([]);
});

test('every production manifest requirement has an owned executable or runtime contract necessity witness', function (): void {
    $root = dirname(__DIR__, 2);
    $inventory = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/dependency-necessity.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(FeatureDependencyOwnership::inventoryProblems($root))->toBe([])
        ->and(array_keys($inventory['packages']))->toBe(['attachments', 'core', 'forum', 'poll', 'voice-message', 'webhooks'])
        ->and(array_sum(array_map('count', $inventory['packages'])))->toBe(76);
});

test('dependency necessity inventory rejects incomplete stale unowned and token-only witnesses', function (string $mutation, string $diagnostic): void {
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
            expect(FeatureDependencyOwnership::problems($root, ['forum' => ['manifest' => $manifest, 'sources' => ['use Predis\\Client;']]]))->toBe([]);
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
    expect(implode("\n", FeatureDependencyOwnership::inventoryProblems($root, $inventory, $overlay)))->toContain($diagnostic);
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

test('production dynamic and transitive integrations need their declared dependency at runtime', function (string $scenario, string $availability): void {
    $root = dirname(__DIR__, 2);
    $directory = $root.'/var/quality/dependency-runtime-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    // Curl's negative uses a real interpreter without that extension, rather
    // than a constant redefinition or a mocked transport failure.
    $php = $scenario === 'curl' ? [PHP_BINARY, '-n', '-d', 'extension=mbstring', '-d', 'extension=ctype', ...($availability === 'available' ? ['-d', 'extension=curl'] : [])] : [PHP_BINARY];

    try {
        $process = new Process([...$php, $root.'/tests/Fixtures/Architecture/dependency-runtime-probe.php', $scenario, $availability, $directory], $root);
        $process->run();

        if ($availability === 'unavailable' && in_array($scenario, ['core bus', 'webhook bus', 'webhook queue'], true)) {
            // PHP cannot catch an exception thrown while composing a trait.
            // The subprocess must fail at the exact controlled production edge.
            $dependency = $scenario === 'webhook queue' ? 'illuminate/queue' : 'illuminate/bus';
            $owner = $scenario === 'core bus' ? 'core/src/Authorization/Internal/Jobs/ReauthorizeScopedWork.php' : 'webhooks/src/Internal/Jobs/DeliverWebhook.php';
            expect($process->getExitCode())->toBe(255)
                ->and($process->getErrorOutput())->toContain('Controlled unavailable '.$dependency, 'packages/'.$owner)
                ->and(InstalledVersions::isInstalled($dependency))->toBeTrue();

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
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
})->with(['filesystem', 'core bus', 'webhook bus', 'webhook queue', 'console attribute', 'curl'])->with(['available', 'unavailable']);

test('proves the voice Process dependency through dynamic resolution despite its transitive Laravel installation', function (string $availability): void {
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
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
})->with(['available', 'unavailable']);
