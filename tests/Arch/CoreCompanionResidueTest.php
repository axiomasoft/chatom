<?php

declare(strict_types=1);
use Symfony\Component\Process\Process;

/** @return array<string, string> */
function coreCompanionResidueTermRenames(): array
{
    // Golden owns the historical spellings of the accepted wire terminology.
    $map = json_decode((string) file_get_contents(__DIR__.'/../Golden/rename-map.json'), true, flags: JSON_THROW_ON_ERROR);
    $terms = ['AttachExtensions' => 'PersistExtensionNodeState'];
    foreach ($map['keys'] as $old => $new) {
        $terms[$old] = $new;
        $terms[ucfirst($old)] = ucfirst($new);
        $terms[strtoupper($old)] = strtoupper($new);
    }

    return $terms;
}

/** The typed configuration changes the reader, not the existing optional-capability field or its limit. */
function coreCompanionResidueReaderRenames(): array
{
    return [
        preg_quote("attachments: (bool) (\$config['attachments'] ?? true),", '~') => preg_quote("attachments: \$config->bool('attachments', true),", '~'),
    ];
}

/**
 * Declared exceptions: residue that a later plan admitted by name, with the limit it was admitted at.
 * A manifest entry that carries a removal item enters the base only when it is listed here.
 *
 * @return array<string, int>
 */
function coreCompanionResidueDeclaredExceptions(): array
{
    $path = 'packages/core/src/Diagnostics/Internal/Services/ConfigurationDiagnostics.php';

    return [
        $path."\n".'~^'.preg_quote('if ($definitions->plugins->messageFiles === null && $definitions->spaces->get($spaceId)->featureEnabled(Capability::Attachments->value)) {', '~').'$~' => 1,
        $path."\n".'~^'.preg_quote("message: 'attachments are enabled but no message file provider is registered.',", '~').'$~' => 1,
        $path."\n".'~^'.preg_quote("remediation: 'Install axiomasoft/chatom-attachments or register a MessageFileSource via PluginRegistrar::messageFiles().',", '~').'$~' => 1,
    ];
}

/** Core owns the file vocabulary of a message: these files may name attachments, the `webhook` term stays residue. */
function coreCompanionResidueFileVocabulary(): array
{
    return [
        'packages/core/src/Capabilities/Enums/Capability.php',
        'packages/core/src/Capabilities/Internal/Services/CapabilityCompiler.php',
        'packages/core/src/Messages/Data/MessageView.php',
        'packages/core/src/Messages/Enums/RejectionCode.php',
        'packages/core/src/Messages/Http/Resources/MessageResource.php',
        'packages/core/src/Messages/Internal/Http/Requests/SendMessageRequest.php',
        'packages/core/src/Messages/Internal/Pipeline/PersistMessage.php',
        'packages/core/src/Messages/Internal/Views/MessageViewMapper.php',
        'packages/core/src/Plugins/PluginRegistrar.php',
        'packages/core/src/Storage/Contracts/MessageFileSource.php',
        'packages/core/src/Storage/Enums/MediaKind.php',
    ];
}

/** @return list<string> */
function coreCompanionResidueProblems(string $root, string $manifest, ?string $base = null): array
{
    $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    $problems = [];
    expect($data['schema'])->toBe('chatom-core-residue/v1');
    $entries = $data['entries'];
    $counts = array_fill(0, count($entries), 0);
    $keys = [];
    foreach ($entries as $entry) {
        expect($entry['max'])->toBeInt()->toBeGreaterThan(0);
        expect($entry['owner'])->toMatch('/^(?:(?:PLAN3\.)?P(?:04\.3|08\.[123]|10\.1)|PLAN5\.P\d+\.\d+)$/');

        if (str_starts_with($entry['owner'], 'PLAN5.')) {
            // A residue admitted by a later plan is a declared exception: it names the item that removes it.
            expect($entry['removal'] ?? null)->toMatch('/^PLAN5\.P\d+\.\d+$/');
        }
        expect($entry['path'])->toStartWith('packages/core/src/')->toEndWith('.php');
        $key = $entry['path']."\n".$entry['pattern'];
        expect($keys)->not->toContain($key);
        $keys[] = $key;
    }
    $source = $root.'/packages/core/src';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = substr($file->getPathname(), strlen($root) + 1);
        foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if (preg_match(in_array($path, coreCompanionResidueFileVocabulary(), true) ? '/webhook/i' : '/attachment|webhook/i', $line) !== 1) {
                continue;
            }
            $matched = false;
            foreach ($entries as $index => $entry) {
                if ($entry['path'] === $path && preg_match($entry['pattern'], trim($line)) === 1) {
                    $counts[$index]++;
                    $matched = true;
                }
            }

            if (! $matched) {
                $problems[] = 'unlisted residue: '.$path.':'.($number + 1).' '.trim($line);
            }
        }
    }
    foreach ($entries as $index => $entry) {
        if ($counts[$index] === 0 || $counts[$index] > $entry['max']) {
            $problems[] = 'residue count: '.$entry['path'].' actual='.$counts[$index].' max='.$entry['max'];
        }
    }

    if ($base !== null) {
        $previous = json_decode($base, true, flags: JSON_THROW_ON_ERROR);
        $limits = [];
        foreach ($previous['entries'] as $entry) {
            // The glossary changes spelling only; the complete regex and limit remain binding.
            $pattern = strtr($entry['pattern'], [...coreCompanionResidueTermRenames(), ...coreCompanionResidueReaderRenames()]);
            $limits[$entry['path']."\n".$pattern] = $entry['max'];
        }
        foreach ($entries as $entry) {
            $key = $entry['path']."\n".$entry['pattern'];

            // Only a named exception enters the base, at the limit it was admitted at; the base keeps it from growing afterwards.
            if (isset($entry['removal']) && isset(coreCompanionResidueDeclaredExceptions()[$key])) {
                $limits[$key] ??= coreCompanionResidueDeclaredExceptions()[$key];
            }
        }
        foreach ($entries as $entry) {
            $key = $entry['path']."\n".$entry['pattern'];

            if (! isset($limits[$key]) || $entry['max'] > $limits[$key]) {
                $problems[] = 'residue inventory growth: '.$entry['path'];
            }
        }
    }

    return $problems;
}

test('core companion residue matches the shrink-only inventory', function (): void {
    $root = getenv('CHATOM_CORE_RESIDUE_ROOT') ?: dirname(__DIR__, 2);
    $manifest = getenv('CHATOM_CORE_RESIDUE_MANIFEST') ?: __DIR__.'/core-companion-residue.json';
    $basePath = getenv('CHATOM_CORE_RESIDUE_BASE_PATH');
    $base = is_string($basePath) && $basePath !== '' ? (string) file_get_contents($basePath) : null;

    if ($base === null) {
        foreach (['HEAD', 'HEAD^'] as $revision) {
            $result = new Process(['git', 'show', $revision.':tests/Arch/core-companion-residue.json'], dirname(__DIR__, 2));
            $result->run();

            if ($result->isSuccessful()) {
                $previous = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                // The typed configuration materializes exactly this historical config default in its typed
                // section. Prove the literal exists at the same base revision before
                // admitting its relocation; this does not permit other new residue.
                $config = new Process(['git', 'show', $revision.':packages/core/config/chatom.php'], dirname(__DIR__, 2));
                $config->mustRun();

                if (str_contains($config->getOutput(), "'webhook_deliveries' => 'chatom_webhook_deliveries',")) {
                    $previous['entries'][] = [
                        'path' => 'packages/core/src/Configuration/Internal/Sections/StorageSection.php',
                        'pattern' => "~^'webhook_deliveries' => 'chatom_webhook_deliveries',$~",
                        'max' => 1,
                        'owner' => 'PLAN3.P08.2',
                    ];
                }
                // A Git-proven relocation preserves residue identity and its original limit.
                $renames = new Process(['git', 'diff', '--name-status', '-z', '-M', $revision, '--', 'packages/core/src'], dirname(__DIR__, 2));
                $renames->mustRun();
                $fields = explode("\0", rtrim($renames->getOutput(), "\0"));
                $paths = [];
                for ($index = 0; $index < count($fields);) {
                    $status = $fields[$index++];
                    $from = $fields[$index++] ?? '';

                    if (str_starts_with($status, 'R') || str_starts_with($status, 'C')) {
                        $to = $fields[$index++] ?? '';

                        if (str_starts_with($status, 'R')) {
                            $paths[$from] = $to;
                        }
                    }
                }
                foreach ($previous['entries'] as &$entry) {
                    $entry['path'] = $paths[$entry['path']] ?? $entry['path'];
                }
                unset($entry);
                expect(coreCompanionResidueProblems($root, $manifest, json_encode($previous, JSON_THROW_ON_ERROR)))->toBe([]);
            }
        }
    }
    expect(coreCompanionResidueProblems($root, $manifest, $base))->toBe([]);
});

test('residue terminology renames preserve the inventory and reject larger limits or broader patterns', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = __DIR__.'/core-companion-residue.json';
    $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    $previous = $data;
    foreach ($previous['entries'] as &$entry) {
        $entry['pattern'] = strtr($entry['pattern'], array_flip(coreCompanionResidueTermRenames()));
    }
    unset($entry);
    $base = json_encode($previous, JSON_THROW_ON_ERROR);
    expect(coreCompanionResidueProblems($root, $manifest, $base))->toBe([]);

    // An inventory with nothing left has no limit to raise or pattern to widen.
    if ($data['entries'] === []) {
        return;
    }
    $temporary = tempnam(sys_get_temp_dir(), 'chatom-residue-');

    try {
        $data['entries'][0]['max']++;
        file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR));
        expect(coreCompanionResidueProblems($root, $temporary, $base))
            ->toContain('residue inventory growth: '.$data['entries'][0]['path']);
        $data['entries'][0]['max']--;
        $data['entries'][0]['pattern'] = '~attachment~i';
        file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR));
        expect(coreCompanionResidueProblems($root, $temporary, $base))
            ->toContain('residue inventory growth: '.$data['entries'][0]['path']);
    } finally {
        unlink($temporary);
    }
});

test('declared residue exceptions admit only the approved entries', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = __DIR__.'/core-companion-residue.json';
    $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);

    // An inventory with nothing left has no exception to admit.
    if ($data['entries'] === []) {
        return;
    }
    $bases = [
        'before the exceptions' => json_encode(['schema' => $data['schema'], 'entries' => []], JSON_THROW_ON_ERROR),
        'after the exceptions' => json_encode($data, JSON_THROW_ON_ERROR),
    ];

    // The approved entries enter a base that lacks them.
    expect(coreCompanionResidueProblems($root, $manifest, $bases['before the exceptions']))->toBe([]);

    $path = $data['entries'][0]['path'];
    $widened = $data;
    $widened['entries'][0]['pattern'] = '~attachment~i';
    $widened['entries'][0]['max'] = 3;
    $added = $data;
    $added['entries'][] = [
        'path' => $path,
        'pattern' => '~attachment~i',
        'max' => 1,
        'owner' => 'PLAN5.P2.9',
        'removal' => 'PLAN5.P9.9',
    ];
    $temporary = tempnam(sys_get_temp_dir(), 'chatom-residue-');

    try {
        // Carrying a removal item admits no other path, pattern or limit.
        foreach ([$widened, $added] as $candidate) {
            file_put_contents($temporary, json_encode($candidate, JSON_THROW_ON_ERROR));

            foreach ($bases as $base) {
                expect(coreCompanionResidueProblems($root, $temporary, $base))
                    ->toContain('residue inventory growth: '.$path);
            }
        }
    } finally {
        unlink($temporary);
    }
});
