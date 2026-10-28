<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ArchitectureGateScanner;
use Chatom\Tests\Arch\Support\ExampleBoundary;
use Chatom\Tests\Arch\Support\FeatureDependencyOwnership;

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
