<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Support\Bootstrap\ProviderLifecycleRules;

/**
 * D8: Laravel processes `$bindings`/`$singletons` of a provider even when register() returns early, and boot() runs
 * for every registered provider. A module provider therefore declares neither property and gates both phases on the
 * answer of Plugins::module(); core never decides for a module. The one exception while inactive: a module that owns a
 * space of its own may name it (`offerInactiveSpace()`, D33) so its journal rows stay installed-inactive. The rules are
 * checked on the syntax tree (ProviderLifecycleRules); the providers are the ones the package ships for discovery
 * whose namespace belongs to a module owner of the catalogue.
 */
const MODULE_IDS = ['chatom.attachments', 'chatom.voice-message', 'chatom.poll', 'chatom.webhooks', 'chatom.forum'];

/** @return array<string, string> provider class => source file */
function moduleProviderSources(): array
{
    $catalogue = OwnersCatalogue::repository();
    $prefixes = [];

    foreach ($catalogue->owners() as $owner) {
        if (! in_array($owner, ['core', 'testkit'], true)) {
            $prefixes = [...$prefixes, ...$catalogue->category($owner, 'namespaces')];
        }
    }
    $sources = [];

    foreach ($catalogue->providers() as $provider) {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($provider, $prefix)) {
                $sources[$provider] = (string) new ReflectionClass($provider)->getFileName();
            }
        }
    }

    return $sources;
}

test('every module ships one provider for discovery', function (): void {
    expect(array_map(static fn (string $class): string => (new ReflectionClass($class))->getShortName(), array_keys(moduleProviderSources())))
        ->toEqualCanonicalizing(['AttachmentsServiceProvider', 'ForumServiceProvider', 'PollServiceProvider', 'VoiceMessageServiceProvider', 'WebhooksServiceProvider']);
});

test('a module provider registers nothing before Plugins::module and nothing while inactive', function (): void {
    $violations = [];

    foreach (moduleProviderSources() as $provider => $file) {
        foreach (ProviderLifecycleRules::violations((string) file_get_contents($file)) as $violation) {
            $violations[] = "{$provider}: {$violation}";
        }
    }

    expect($violations)->toBe([]);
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

/** A provider that follows the rules; each negative control below breaks exactly one of them. */
const MODULE_PROVIDER_GOOD = <<<'PHP'
    <?php
    final class GoodServiceProvider extends ServiceProvider
    {
        private bool $active = false;
        public function register(): void
        {
            $this->active = Plugins::module($this->app, GoodPlugin::class);
            if (! $this->active) {
                $this->offerInactiveSpace();
                return;
            }
            $this->app->bind(Service::class, Implementation::class);
        }
        public function boot(): void
        {
            if (! $this->active) {
                return;
            }
            $this->loadMigrationsFrom(__DIR__);
        }
        private function offerInactiveSpace(): void {}
    }
    PHP;

test('the rules accept a provider that follows them', function (): void {
    expect(ProviderLifecycleRules::violations(MODULE_PROVIDER_GOOD))->toBe([]);
});

test('negative control: each broken rule is caught', function (string $search, string $replace, string $violation): void {
    $bad = str_replace($search, $replace, MODULE_PROVIDER_GOOD);

    expect($bad)->not->toBe(MODULE_PROVIDER_GOOD)
        ->and(ProviderLifecycleRules::violations($bad))->toContain($violation);
})->with([
    '$bindings property' => ['private bool $active = false;', 'private bool $active = false; public array $bindings = [];', 'declares $bindings'],
    '$singletons property' => ['private bool $active = false;', 'private bool $active = false; public $singletons = [];', 'declares $singletons'],
    'promoted $bindings' => ['private bool $active = false;', 'private bool $active = false; public function __construct($app, public array $bindings = []) { parent::__construct($app); }', 'promotes $bindings'],
    'deferred provider' => ['extends ServiceProvider', 'extends ServiceProvider implements DeferrableProvider', 'is a deferred provider'],
    'binding before the decision' => ['        $this->active = Plugins::module(', '        $this->app->bind(Early::class);'."\n".'        $this->active = Plugins::module(', 'register() does something before `$this->active = Plugins::module(...)`'],
    'binding while inactive' => ['            $this->offerInactiveSpace();', '            $this->app->bind(Leak::class);', 'register() does not return right after `if (! $this->active)`'],
    'missing register guard' => ["        if (! \$this->active) {\n            \$this->offerInactiveSpace();\n            return;\n        }\n", '', 'register() does not return right after `if (! $this->active)`'],
    'unguarded boot' => ["        if (! \$this->active) {\n            return;\n        }\n        \$this->loadMigrationsFrom", '        $this->loadMigrationsFrom', 'boot() is not guarded by `if (! $this->active) { return; }`'],
    'guard with else' => ["            return;\n        }\n        \$this->loadMigrationsFrom(__DIR__);", "            return;\n        } else {\n            \$this->loadMigrationsFrom(__DIR__);\n        }", 'boot() is not guarded by `if (! $this->active) { return; }`'],
    'Plugins::add' => ['$this->app->bind(Service::class, Implementation::class);', 'Plugins::add($this->app, GoodPlugin::class);', 'calls Plugins::add()'],
    'trait carrying $bindings' => ['private bool $active = false;', 'use HasBindings; private bool $active = false;', 'uses a trait'],
    'parent carrying $singletons' => ['extends ServiceProvider', 'extends BaseModuleProvider', 'does not extend ServiceProvider directly'],
    'binding in offerInactiveSpace' => ['private function offerInactiveSpace(): void {}', 'private function offerInactiveSpace(): void { $this->app->bind(Leak::class, Leak::class); }', 'offerInactiveSpace() does more than read and set the offered spaces'],
    'hook in offerInactiveSpace' => ['private function offerInactiveSpace(): void {}', 'private function offerInactiveSpace(): void { $this->app->booting(static fn () => 1); }', 'offerInactiveSpace() does more than read and set the offered spaces'],
    'decision about another module' => ['Plugins::module($this->app, GoodPlugin::class)', 'Plugins::module($this->app, OtherPlugin::class)', 'register() does something before `$this->active = Plugins::module(...)`'],
    'decision with a side effect in the argument' => ['Plugins::module($this->app, GoodPlugin::class)', 'Plugins::module($this->leak(), GoodPlugin::class)', 'register() does something before `$this->active = Plugins::module(...)`'],
]);

test('negative control: Plugins::add through an alias is caught', function (): void {
    $bad = str_replace('<?php', '<?php use Chatom\\Plugins\\Plugins as P;', MODULE_PROVIDER_GOOD);
    $bad = str_replace('$this->app->bind(Service::class, Implementation::class);', 'P::add($this->app, GoodPlugin::class);', $bad);

    expect(ProviderLifecycleRules::violations($bad))->toContain('calls Plugins::add()');
});
