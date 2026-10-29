<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use PHPUnit\Framework\Assert;
use RuntimeException;

/** Semantic observations come from the detector; PHPUnit alone counts executed assertions. */
final class ConformanceProofControl
{
    public const MANIFEST = 'tests/Arch/fixtures/conformance-proof-controls.json';

    public const VERSION = 'documentation-boundary/v1';

    public static function documentation(string $description): void
    {
        $root = dirname(__DIR__, 3);
        $proof = 'tests/Arch/DocumentationBoundaryTest.php::'.$description;
        $bytes = (string) file_get_contents($root.'/'.self::MANIFEST);
        $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $control = $manifest['cases'][$proof] ?? throw new RuntimeException('Missing canonical control: '.$proof);
        $input = $control['input'];
        $findings = conformanceDocumentationBoundary($input['document'], $input['path'], array_fill_keys($input['public_types'], true));
        $actual = ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected',
            'diagnostic' => $findings === [] ? '' : explode(' ', $findings[0], 2)[0]];
        $assertions = [];
        foreach ($control['assertions'] as $name => $expected) {
            Assert::assertSame($expected, $actual[$name], $proof.' '.$name);
            $assertions[$name] = ['actual' => $actual[$name], 'passed' => true];
        }

        $destination = getenv('CHATOM_PROOF_REPORT');

        if ($destination === false || $destination === '') {
            return;
        }
        $report = ['schema' => 'chatom-detector-report/v1', 'source_sha' => conformanceHead($root),
            'environment' => ['php' => PHP_VERSION, 'php_binary' => PHP_BINARY,
                'database' => getenv('DB_CONNECTION'), 'database_name' => getenv('DB_DATABASE')],
            'cases' => [['proof_ref' => $proof, 'kind' => $control['kind'], 'fixture_sha256' => hash('sha256', $bytes),
                'detector_version' => self::VERSION, 'outcome' => $actual['outcome'], 'diagnostic' => $actual['diagnostic'],
                'assertions' => $assertions]]];
        // A fresh path prevents stale output or a second test from impersonating this case.
        $stream = fopen($destination, 'x');

        if ($stream === false) {
            throw new RuntimeException('Cannot create fresh detector output: '.$destination);
        }
        fwrite($stream, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        fclose($stream);
    }
}
