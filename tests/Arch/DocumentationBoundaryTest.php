<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;

require_once dirname(__DIR__, 2).'/scripts/architecture-conformance.php';
require_once __DIR__.'/Support/ConformanceProofControl.php';

test('documentation boundary accepts classified API SPI and package owned examples', function (): void {
    ConformanceProofControl::documentation('documentation boundary accepts classified API SPI and package owned examples');
});

test('documentation boundary accepts multiline classified API SPI grouped imports', function (): void {
    ConformanceProofControl::documentation('documentation boundary accepts multiline classified API SPI grouped imports');
});

test('documentation boundary rejects multiline core and sibling Internal grouped imports at their source line', function (): void {
    ConformanceProofControl::documentation('documentation boundary rejects multiline core and sibling Internal grouped imports at their source line');
});

test('documentation boundary rejects core and sibling Internal FQCN imports and source links', function (): void {
    ConformanceProofControl::documentation('documentation boundary rejects core and sibling Internal FQCN imports and source links');
});

test('documentation boundary rejects an unpublished class instead of blessing a plausible name', function (): void {
    ConformanceProofControl::documentation('documentation boundary rejects an unpublished class instead of blessing a plausible name');
});

test('documentation boundary is bounded to code references and source links', function (): void {
    expect(conformanceDocumentationBoundary('Ordinary prose can discuss Chatom\\Messages\\Internal\\Service without being a code example.', 'guide.md', []))->toBe([]);
    expect(conformanceDocumentationBoundary('`App\\Chatom\\Models\\HostMessage`', 'guide.md', []))->toBe([]);
});

test('package docs and author guides use classified extension boundaries', function (): void {
    $findings = conformanceDocumentationFindings(dirname(__DIR__, 2));
    ConformanceProofControl::verify('tests/Arch/DocumentationBoundaryTest.php::package docs and author guides use classified extension boundaries',
        'documentation-repository/v1', ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected',
            'diagnostic' => $findings === [] ? '' : explode(' ', $findings[0], 2)[0]]);
});
