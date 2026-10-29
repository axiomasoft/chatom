<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

require_once dirname(__DIR__, 3).'/scripts/architecture-conformance.php';

use Closure;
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
    public static function rejections(string $proof, string $version, array $attempts, ?string $dataset = null): void
    {
        self::verify($proof, $version, self::exceptions($attempts), $dataset);
    }

    /** Observe the same invocation that the owning test asserts; never repeat a stateful operation. */
    public static function observeException(callable $attempt, array &$observations, string $name): Closure
    {
        return static function () use ($attempt, &$observations, $name): mixed {
            $base = $name;
            $index = 1;
            while (array_key_exists($name, $observations)) {
                $name = $base.'#'.++$index;
            }

            try {
                $result = $attempt();
                $observations[$name] = null;

                return $result;
            } catch (Throwable $exception) {
                $observations[$name] = ['class' => $exception::class, 'message' => $exception->getMessage()];

                throw $exception;
            }
        };
    }

    public static function verifyExceptions(string $proof, string $version, array $observations, ?string $dataset = null): void
    {
        $rejected = $observations !== [] && ! in_array(null, $observations, true);
        self::verify($proof, $version, [...$observations, 'outcome' => $rejected ? 'rejected' : 'accepted',
            'diagnostic' => implode("\n", array_unique(array_column(array_filter($observations), 'message')))], $dataset);
    }

    /** Preserve detector findings before the owning test compares them with its legal empty result. */
    public static function observeFindings(array $findings, array &$observations, string $name): array
    {
        $base = $name;
        $index = 1;
        while (array_key_exists($name, $observations)) {
            $name = $base.'#'.++$index;
        }
        $observations[$name] = $findings;

        return $findings;
    }

    public static function verifyFindings(string $proof, string $version, array $observations, ?string $dataset = null): void
    {
        if ($observations === []) {
            throw new RuntimeException('No detector findings observed: '.$proof);
        }
        $accepted = array_filter($observations, static fn (array $findings): bool => $findings !== []) === [];
        self::verify($proof, $version, [...$observations, 'outcome' => $accepted ? 'accepted' : 'rejected',
            'diagnostic' => $accepted ? '' : json_encode($observations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)], $dataset);
    }

    public static function exceptions(array $attempts): array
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
                $message = str_replace(dirname(__DIR__, 3).'/', '<root>/', $exception->getMessage());
                $observations[$name] = ['class' => $exception::class, 'message' => $message];
                $diagnostics[] = $message;
            }
        }

        return [...$observations,
            'outcome' => $rejected ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", array_unique($diagnostics))];
    }

    /** One PHPUnit assertion per named observation; callers supply detector results, never success flags or counts. */
    public static function verify(string $proof, string $version, array $actual, ?string $dataset = null): void
    {
        // Development observations are unqualified raw data, even when the canonical expectation is absent or red.
        $observations = getenv('CHATOM_PROOF_OBSERVATIONS');

        if (is_string($observations) && $observations !== '') {
            file_put_contents($observations, json_encode(['proof_ref' => $proof, 'detector_version' => $version,
                'dataset' => $dataset, 'observations' => $actual], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
        }
        $root = dirname(__DIR__, 3);
        $bytes = (string) file_get_contents($root.'/'.self::MANIFEST);
        $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $control = $manifest['cases'][$proof] ?? throw new RuntimeException('Missing canonical control: '.$proof);
        $expected = $dataset === null ? $control['assertions'] : ($control['assertions'][$dataset] ?? []);

        if (($control['detector_version'] ?? null) !== $version || ($control['assertions'] ?? []) === []
            || ! is_array($expected) || $expected === [] || array_keys($expected) !== array_keys($actual)
            || (($control['input']['datasets'] ?? null) !== null) !== ($dataset !== null)
            || ($dataset !== null && ! in_array($dataset, $control['input']['datasets'], true))
            || ! in_array($actual['outcome'] ?? null, ['accepted', 'rejected'], true)
            || ! is_string($actual['diagnostic'] ?? null)) {
            throw new RuntimeException('Unbound detector observations: '.$proof);
        }
        $assertions = [];
        foreach ($expected as $name => $value) {
            Assert::assertSame($value, $actual[$name], $proof.' '.$name);
            $assertions[$name] = ['actual' => $actual[$name], 'passed' => true];
        }

        $destination = getenv('CHATOM_PROOF_REPORT');

        if ($destination === false || $destination === '') {
            return;
        }
        $dirty = conformanceSourceDirty($root);
        $case = ['proof_ref' => $proof, 'kind' => $control['kind'], 'fixture_sha256' => hash('sha256', $bytes),
            'detector_version' => $version, 'outcome' => $actual['outcome'], 'diagnostic' => $actual['diagnostic'],
            'assertion_count' => Assert::getCount(), 'assertions' => $assertions];

        if ($dataset !== null) {
            $case['datasets'] = [$dataset => Assert::getCount()];
            $case['assertions'] = [$dataset => ['actual' => $actual, 'passed' => true]];
        }
        $report = ['schema' => 'chatom-detector-report/v1', 'source_sha' => $dirty ? null : conformanceHead($root),
            'source_dirty' => $dirty,
            'environment' => ['php' => PHP_VERSION, 'php_binary' => PHP_BINARY,
                'database' => getenv('DB_CONNECTION'), 'database_name' => getenv('DB_DATABASE'), 'auth_model' => getenv('AUTH_MODEL')],
            'cases' => [$case]];

        if ($dataset !== null && is_file($destination)) {
            $previous = json_decode((string) file_get_contents($destination), true, flags: JSON_THROW_ON_ERROR);
            $prior = $previous['cases'][0] ?? [];

            if (($prior['proof_ref'] ?? null) !== $proof || ($prior['fixture_sha256'] ?? null) !== hash('sha256', $bytes)
                || ($previous['source_sha'] ?? null) !== $report['source_sha']
                || ! isset($prior['datasets']) || isset($prior['datasets'][$dataset])) {
                throw new RuntimeException('Cannot append unrelated or repeated dataset: '.$proof);
            }
            $case['datasets'] = [...$prior['datasets'], ...$case['datasets']];
            $case['assertions'] = [...$prior['assertions'], ...$case['assertions']];
            // Match the source fixture order, independent of PHPUnit's random execution order.
            $ordered = [];
            foreach ($control['input']['datasets'] as $name) {
                if (isset($case['assertions'][$name])) {
                    $ordered[$name] = $case['assertions'][$name];
                }
            }
            $case['assertions'] = $ordered;
            $case['assertion_count'] = array_sum($case['datasets']);
            $observed = array_column(array_values($ordered), 'actual');
            $case['outcome'] = count(array_unique(array_column($observed, 'outcome'))) === 1 ? $actual['outcome'] : 'mixed';
            $case['diagnostic'] = implode("\n", array_unique(array_column($observed, 'diagnostic')));
            $report['cases'] = [$case];
            file_put_contents($destination, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

            return;
        }
        // A fresh path prevents stale output or a second test from impersonating this case.
        $stream = fopen($destination, 'x');

        if ($stream === false) {
            throw new RuntimeException('Cannot create fresh detector output: '.$destination);
        }
        fwrite($stream, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        fclose($stream);
    }
}
