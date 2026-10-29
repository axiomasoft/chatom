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

test('documentation datasets reject each unpublished reference with its actual source diagnostic', function (string $document): void {
    $findings = conformanceDocumentationBoundary($document, 'guide.md', []);
    ConformanceProofControl::verify('tests/Arch/DocumentationBoundaryTest.php::documentation datasets reject each unpublished reference with its actual source diagnostic',
        'documentation-boundary/v1', ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected',
            'diagnostic' => implode("\n", $findings)], $this->dataName());
})->with([
    'unpublished' => ['`Chatom\\Events\\ImaginaryWriter::class`'],
    'internal' => ['`Chatom\\Messages\\Internal\\MessageExtensionResolver::class`'],
]);

test('package docs and author guides use classified extension boundaries', function (): void {
    $findings = conformanceDocumentationFindings(dirname(__DIR__, 2));
    ConformanceProofControl::verify('tests/Arch/DocumentationBoundaryTest.php::package docs and author guides use classified extension boundaries',
        'documentation-repository/v1', ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected',
            'diagnostic' => $findings === [] ? '' : explode(' ', $findings[0], 2)[0]]);
});

/** @return list<string> */
function selectedArchitectureFactFindings(string $path, string $document, array $needles): array
{
    $findings = [];
    foreach ($needles as $needle) {
        if (! str_contains($document, $needle)) {
            $findings[] = 'CONTRACT_FACT_MISSING '.$path.': '.$needle;
        }
    }

    return $findings;
}

test('selected architecture declarations retain the adopted boundary support and compatibility facts', function (): void {
    $proof = 'tests/Arch/DocumentationBoundaryTest.php::selected architecture declarations retain the adopted boundary support and compatibility facts';
    $observations = [];
    foreach (ConformanceProofControl::control($proof)['input']['requirements'] as $path => $needles) {
        $observations[$path] = selectedArchitectureFactFindings($path, (string) file_get_contents(dirname(__DIR__, 2).'/'.$path), $needles);
        expect($observations[$path])->toBe([], $path);
    }
    ConformanceProofControl::verifyFindings($proof, 'selected-architecture-facts/v1', $observations);
});

test('selected architecture declarations reject a missing required fact from each authoritative source', function (): void {
    $proof = 'tests/Arch/DocumentationBoundaryTest.php::selected architecture declarations reject a missing required fact from each authoritative source';
    $observations = [];
    foreach (ConformanceProofControl::control($proof)['input']['requirements'] as $path => $needles) {
        $document = (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
        $invalid = str_replace($needles[0], '', $document);
        $observations[$path] = selectedArchitectureFactFindings($path, $invalid, $needles);
        expect($observations[$path])->toBe(['CONTRACT_FACT_MISSING '.$path.': '.$needles[0]]);
    }
    ConformanceProofControl::verifyFindings($proof, 'selected-architecture-facts/v1', $observations);
});
