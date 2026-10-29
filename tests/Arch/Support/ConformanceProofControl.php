<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/** Semantic observations come from the detector; PHPUnit alone counts executed assertions. */
final class ConformanceProofControl
{
    public const MANIFEST = 'tests/Arch/fixtures/conformance-proof-controls.json';

    public const VERSION = 'documentation-boundary/v1';

    public static function documentation(string $description): void
    {
        $proof = 'tests/Arch/DocumentationBoundaryTest.php::'.$description;
        $control = self::control($proof);
        $input = $control['input'];
        $findings = [];

        if (isset($input['examples'])) {
            foreach ($input['examples'] as $name => $example) {
                $findings[$name] = conformanceDocumentationBoundary($example['document'], $example['path'], array_fill_keys($example['public_types'], true));
            }
            $flat = array_merge(...array_values($findings));
        } else {
            $findings = conformanceDocumentationBoundary($input['document'], $input['path'], array_fill_keys($input['public_types'], true));
            $flat = $findings;
        }
        self::verify($proof, self::VERSION, ['findings' => $findings,
            'outcome' => $flat === [] ? 'accepted' : 'rejected',
            'diagnostic' => $flat === [] ? '' : (isset($input['examples']) ? implode("\n", $flat) : explode(' ', $flat[0], 2)[0])]);
    }

    public static function control(string $proof): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/'.self::MANIFEST), true, flags: JSON_THROW_ON_ERROR);

        return $manifest['cases'][$proof] ?? throw new RuntimeException('Missing canonical control: '.$proof);
    }

    /** Execute every invalid input and preserve its actual exception, including a missing rejection. */
    public static function rejections(string $proof, string $version, array $attempts): void
    {
        $observations = [];
        $diagnostics = [];
        $rejected = $attempts !== [];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $observations[$name] = null;
                $rejected = false;
            } catch (Throwable $exception) {
                $observations[$name] = ['class' => $exception::class, 'message' => $exception->getMessage()];
                $diagnostics[] = $exception->getMessage();
            }
        }
        self::verify($proof, $version, [...$observations,
            'outcome' => $rejected ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", array_unique($diagnostics))]);
    }

    /** One PHPUnit assertion per named observation; callers supply detector results, never success flags or counts. */
    public static function verify(string $proof, string $version, array $actual): void
    {
        $root = dirname(__DIR__, 3);
        $bytes = (string) file_get_contents($root.'/'.self::MANIFEST);
        $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $control = $manifest['cases'][$proof] ?? throw new RuntimeException('Missing canonical control: '.$proof);

        if (($control['detector_version'] ?? null) !== $version || ($control['assertions'] ?? []) === []
            || array_keys($control['assertions']) !== array_keys($actual)
            || ! in_array($actual['outcome'] ?? null, ['accepted', 'rejected'], true)
            || ! is_string($actual['diagnostic'] ?? null)) {
            throw new RuntimeException('Unbound detector observations: '.$proof);
        }
        $assertions = [];
        foreach ($control['assertions'] as $name => $expected) {
            Assert::assertSame($expected, $actual[$name], $proof.' '.$name);
            $assertions[$name] = ['actual' => $actual[$name], 'passed' => true];
        }

        $destination = getenv('CHATOM_PROOF_REPORT');

        if ($destination === false || $destination === '') {
            return;
        }
        $dirty = conformanceSourceDirty($root);
        $report = ['schema' => 'chatom-detector-report/v1', 'source_sha' => $dirty ? null : conformanceHead($root),
            'source_dirty' => $dirty,
            'environment' => ['php' => PHP_VERSION, 'php_binary' => PHP_BINARY,
                'database' => getenv('DB_CONNECTION'), 'database_name' => getenv('DB_DATABASE')],
            'cases' => [['proof_ref' => $proof, 'kind' => $control['kind'], 'fixture_sha256' => hash('sha256', $bytes),
                'detector_version' => $version, 'outcome' => $actual['outcome'], 'diagnostic' => $actual['diagnostic'],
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
