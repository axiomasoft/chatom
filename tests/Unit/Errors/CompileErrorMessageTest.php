<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Schema\Exceptions\InvalidSchemaException;

const COMPILE_ERROR_DOCS = 'https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#';

it('renders the schema family in the shared format', function (): void {
    expect(InvalidSchemaException::fromProblems(['component [poll] depends on unknown component [votes]'])->getMessage())->toBe(
        "Invalid chatom schema (1 problem):\n - component [poll] depends on unknown component [votes]\n"
        ."Fix: Fix the component or space declaration named on each line, then run `php artisan chatom:schema:doctor`.\n"
        .'Docs: '.COMPILE_ERROR_DOCS.'invalid-schema',
    );
});

it('renders the configuration family in the shared format with a counted header', function (): void {
    $problems = ['chatom.ids.default: unknown id strategy [x]', 'chatom.spaces: duplicate space id [a]'];
    $exception = InvalidConfigurationException::fromProblems($problems);

    expect($exception->getMessage())->toBe(
        "Invalid chatom configuration (2 problems):\n - chatom.ids.default: unknown id strategy [x]\n - chatom.spaces: duplicate space id [a]\n"
        ."Fix: Fix each listed key in config/chatom.php or in the package config it names; if definitions are cached, run `php artisan chatom:optimize` again.\n"
        .'Docs: '.COMPILE_ERROR_DOCS.'invalid-configuration',
    )->and($exception->problems())->toBe($problems);
});

it('renders the plugin graph family in the shared format and keeps codes', function (): void {
    $exception = InvalidPluginGraphException::fromProblems(['PLUGIN_REQUIRES_DISABLED acme.b → acme.a', 'PLUGIN_CYCLE acme.a → acme.b']);

    expect($exception->getMessage())->toBe(
        "Invalid chatom plugin graph (2 problems):\n - PLUGIN_CYCLE acme.a → acme.b\n - PLUGIN_REQUIRES_DISABLED acme.b → acme.a\n"
        ."Fix: Each line starts with a code (see the docs tables); disable a broken plugin with `chatom.plugins.disabled` until it is fixed.\n"
        .'Docs: '.COMPILE_ERROR_DOCS.'invalid-plugin-graph',
    )->and($exception->codes())->toBe(['PLUGIN_CYCLE', 'PLUGIN_REQUIRES_DISABLED'])
        ->and($exception->context())->toBe(['problems' => 2]);
});

it('renders the plugin family in the shared format', function (): void {
    expect(InvalidPluginException::notAPlugin('Acme\\Nope')->getMessage())->toBe(
        "Invalid chatom plugin (1 problem):\n - PLUGIN_NOT_A_PLUGIN [Acme\\Nope] does not implement Packman\\Plugins\\Contracts\\Registry\\ExtensionPlugin\n"
        ."Fix: Fix the plugin class named on each line, or disable it with `chatom.plugins.disabled`.\n"
        .'Docs: '.COMPILE_ERROR_DOCS.'invalid-plugin',
    );
});

it('renders the pipeline family in the shared format', function (): void {
    $exception = InvalidPipelineException::fromProblems(['acme.audit: unknown operation [message.sendd]']);

    expect($exception->getMessage())->toBe(
        "Invalid operation pipeline (1 problem):\n - acme.audit: unknown operation [message.sendd]\n"
        ."Fix: Fix the operation or stage named on each line; `php artisan chatom:pipelines <operation>` prints the compiled order.\n"
        .'Docs: '.COMPILE_ERROR_DOCS.'invalid-pipeline',
    )->and($exception->problems())->toBe(['acme.audit: unknown operation [message.sendd]']);
});

it('links only to existing docs anchors and hints name registered commands', function (): void {
    $root = dirname(__DIR__, 3);
    $anchors = [];
    $hints = '';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/packages', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = $file->getPathname();

        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/') || str_contains($path, '/vendor/') || str_contains($path, '/node_modules/')) {
            continue;
        }
        $code = (string) file_get_contents($path);
        // CompileErrorMessage::format(title, problems, hint, '<anchor>') — the anchor is the last literal before ")"
        preg_match_all("/CompileErrorMessage::format\(.*?,\s*'([a-z0-9-]+)',?\s*\)/s", $code, $m1);
        preg_match_all("/DocsLink::to\('operations\/errors', '([a-z0-9-]+)'\)/", $code, $m2);
        $anchors = [...$anchors, ...$m1[1], ...$m2[1]];

        if (str_contains($code, 'CompileErrorMessage::format(')) {
            $hints .= $code;
        }
    }
    $anchors = array_values(array_unique($anchors));
    sort($anchors);
    expect($anchors)->toBe(['invalid-configuration', 'invalid-pipeline', 'invalid-plugin', 'invalid-plugin-graph', 'invalid-schema']);

    $page = (string) file_get_contents($root.'/docs/operations/errors.md');
    // GitHub renders the page the link points to; its heading slugs are the anchors (VitePress derives the same ones).
    preg_match_all('/^#{2,3} (.+)$/m', $page, $headings);
    $slugs = array_map(static fn (string $heading): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($heading)), '-'), $headings[1]);
    foreach ($anchors as $anchor) {
        expect($slugs)->toContain($anchor);
    }

    $coreComposer = json_decode((string) file_get_contents($root.'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $declaredCommands = $coreComposer['extra']['chatom']['owns']['commands'] ?? [];
    preg_match_all('/php artisan (chatom:[a-z0-9:-]+)/', $hints, $commands);
    expect($commands[1])->not->toBeEmpty();
    foreach (array_unique($commands[1]) as $command) {
        expect($declaredCommands)->toContain($command);
    }

    preg_match_all('/`(chatom\.[a-z.]+)`/', $hints, $keys);
    $config = (string) file_get_contents($root.'/packages/core/config/chatom.php');
    foreach (array_unique($keys[1]) as $key) {
        expect($config)->toContain("'".substr($key, strrpos($key, '.') + 1)."'");
    }
});
