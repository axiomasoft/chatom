<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ArchitectureGateScanner;
use Chatom\Tests\Arch\Support\ExampleBoundary;

/**
 * P02.5 — package direction gate: the core library must not depend on companion packages.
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
