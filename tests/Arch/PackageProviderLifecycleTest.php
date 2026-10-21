<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Chatom\Tests\Support\Bootstrap\ProviderLifecycleRules;

/**
 * Every first-party provider registers its own plugin first in register() and keeps no activation flag: whether the
 * plugin runs is the graph's answer to `chatom.plugins.disabled`, not the provider's. Core never names a package's
 * plugin id. The rules are checked on the syntax tree (ProviderLifecycleRules); the providers are the ones the package
 * ships for discovery whose namespace belongs to a package owner of the catalogue.
 */
const PACKAGE_PROVIDERS = [
    'Chatom\\Attachments\\AttachmentsServiceProvider',
    'Chatom\\VoiceMessage\\VoiceMessageServiceProvider',
    'Chatom\\Poll\\PollServiceProvider',
    'Chatom\\Webhooks\\WebhooksServiceProvider',
    'Chatom\\Forum\\ForumServiceProvider',
];

/** @return array<string, string> provider class => source file */
function packageProviderSources(): array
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

test('every package ships one provider for discovery', function (): void {
    expect(array_keys(packageProviderSources()))->toEqualCanonicalizing(PACKAGE_PROVIDERS);
});

test('a package provider registers its plugin first and keeps no activation flag', function (): void {
    $violations = [];

    foreach (packageProviderSources() as $provider => $file) {
        foreach (ProviderLifecycleRules::violations((string) file_get_contents($file)) as $violation) {
            $violations[] = "{$provider}: {$violation}";
        }
    }

    expect($violations)->toBe([]);
});

test('core source names no package plugin id', function (): void {
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/packages/core/src', FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
            if ($token->id === T_CONSTANT_ENCAPSED_STRING && in_array(trim($token->text, '\'"'), HostApplication::PACKAGE_IDS, true)) {
                $found[] = $file->getPathname().': '.$token->text;
            }
        }
    }

    expect($found)->toBe([]);
});

/** A provider that follows the rules; each negative control below breaks exactly one of them. */
const PACKAGE_PROVIDER_GOOD = <<<'PHP'
    <?php
    final class GoodServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            Plugins::add($this->app, GoodPlugin::class);
            $this->app->bind(Service::class, Implementation::class);
        }
        public function boot(): void
        {
            $this->loadMigrationsFrom(__DIR__);
        }
    }
    PHP;

test('the rules accept a provider that follows them', function (): void {
    expect(ProviderLifecycleRules::violations(PACKAGE_PROVIDER_GOOD))->toBe([]);
});

test('negative control: each broken rule is caught', function (string $search, string $replace, string $violation): void {
    $bad = str_replace($search, $replace, PACKAGE_PROVIDER_GOOD);

    expect($bad)->not->toBe(PACKAGE_PROVIDER_GOOD)
        ->and(ProviderLifecycleRules::violations($bad))->toContain($violation);
})->with([
    '$bindings property' => ['    public function register(): void', "    public array \$bindings = [];\n    public function register(): void", 'declares $bindings'],
    '$singletons property' => ['    public function register(): void', "    public \$singletons = [];\n    public function register(): void", 'declares $singletons'],
    'promoted $bindings' => ['    public function register(): void', "    public function __construct(\$app, public array \$bindings = []) {}\n    public function register(): void", 'promotes $bindings'],
    'activation flag' => ['    public function register(): void', "    private bool \$active = false;\n    public function register(): void", 'declares $active'],
    'deferred provider' => ['extends ServiceProvider', 'extends ServiceProvider implements DeferrableProvider', 'is a deferred provider'],
    'binding before Plugins::add' => ['Plugins::add($this->app, GoodPlugin::class);', "\$this->app->bind(Early::class);\n Plugins::add(\$this->app, GoodPlugin::class);", 'register() does not start with `Plugins::add($this->app, <Name>Plugin::class)`'],
    'missing Plugins::add' => ['Plugins::add($this->app, GoodPlugin::class);', '', 'register() does not start with `Plugins::add($this->app, <Name>Plugin::class)`'],
    'another plugin registered' => ['GoodPlugin::class', 'OtherPlugin::class', 'register() does not start with `Plugins::add($this->app, <Name>Plugin::class)`'],
    'boot reads the flag' => ['$this->loadMigrationsFrom(__DIR__);', "if (\$this->active) {\n \$this->loadMigrationsFrom(__DIR__);\n }", 'boot() reads an activation flag'],
    'offerInactiveSpace' => ['    public function boot(): void', "    private function offerInactiveSpace(): void {}\n    public function boot(): void", 'declares offerInactiveSpace()'],
    'trait carrying $bindings' => ['    public function register(): void', "    use HasBindings;\n    public function register(): void", 'uses a trait'],
    'parent carrying $singletons' => ['extends ServiceProvider', 'extends BaseModuleProvider', 'does not extend ServiceProvider directly'],
]);

test('negative control: Plugins::add through an alias is the same registration', function (): void {
    $aliased = str_replace('<?php', '<?php use Chatom\\Plugins\\Plugins as P;', PACKAGE_PROVIDER_GOOD);
    $aliased = str_replace('Plugins::add(', 'P::add(', $aliased);

    expect(ProviderLifecycleRules::violations($aliased))->toBe([]);
});
