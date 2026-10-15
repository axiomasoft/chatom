<?php

declare(strict_types=1);

/**
 * D8: Laravel processes `$bindings`/`$singletons` of a provider even when register() returns early, and boot() runs
 * for every registered provider. A module provider therefore declares neither property and gates both phases on the
 * answer of Plugins::module(); core never decides for a module. The one exception while inactive: a module that owns a
 * space of its own may name it (`offerInactiveSpace()`, D33) so its journal rows stay installed-inactive.
 */
const MODULE_PROVIDERS = [
    'attachments' => 'AttachmentsServiceProvider',
    'voice-message' => 'VoiceMessageServiceProvider',
    'poll' => 'PollServiceProvider',
    'webhooks' => 'WebhooksServiceProvider',
    'forum' => 'ForumServiceProvider',
];

const MODULE_IDS = ['chatom.attachments', 'chatom.voice-message', 'chatom.poll', 'chatom.webhooks', 'chatom.forum'];

function moduleProviderSource(string $root, string $package, string $class): string
{
    $base = in_array($package, ['attachments', 'poll', 'voice-message', 'webhooks', 'forum'], true) ? "{$root}/packages/core/modules/{$package}" : "{$root}/packages/{$package}";

    return (string) file_get_contents("{$base}/src/{$class}.php");
}

test('a module provider declares no $bindings or $singletons property', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (MODULE_PROVIDERS as $package => $class) {
        expect(moduleProviderSource($root, $package, $class))->not->toMatch('/\$(bindings|singletons)\b\s*=/');
    }
});

test('a module provider asks Plugins::module first in register() and guards boot() with the same answer', function (): void {
    $root = dirname(__DIR__, 2);

    foreach (MODULE_PROVIDERS as $package => $class) {
        $source = moduleProviderSource($root, $package, $class);

        expect($source)->toMatch('/function register\(\): void\s*\{\s*\$this->active = Plugins::module\(\$this->app, \w+Plugin::class\);\s*if \(! \$this->active\) \{\s*(?:\$this->offerInactiveSpace\(\);\s*)?return;\s*\}/')
            ->and($source)->toMatch('/function boot\(\): void\s*\{\s*if \(! \$this->active\) \{\s*return;\s*\}/')
            ->and($source)->not->toContain('Plugins::add(');
    }
});

test('the core provider never calls Plugins::module', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/src/ChatomServiceProvider.php'))->not->toContain('Plugins::module(');
});

test('core source names no module plugin id', function (): void {
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/packages/core/src', FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
            if ($token->id === T_CONSTANT_ENCAPSED_STRING && in_array(trim($token->text, '\'"'), MODULE_IDS, true)) {
                $found[] = $file->getPathname().': '.$token->text;
            }
        }
    }

    expect($found)->toBe([]);
});

test('negative control: a provider with a $bindings property or an unguarded boot() is caught', function (): void {
    $bad = <<<'PHP'
        final class BadServiceProvider extends ServiceProvider
        {
            public array $bindings = [];
            public function register(): void { Plugins::add($this->app, BadPlugin::class); }
            public function boot(): void { $this->loadMigrationsFrom(__DIR__); }
        }
        PHP;

    expect($bad)->toMatch('/\$(bindings|singletons)\b\s*=/')
        ->and($bad)->not->toMatch('/function boot\(\): void\s*\{\s*if \(! \$this->active\) \{/');
});
