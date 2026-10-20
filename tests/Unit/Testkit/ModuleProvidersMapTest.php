<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Plugins\Plugins;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Support\AllModulesProvider;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

test('the explicit module map matches providers that call Plugins::module in every source root', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $found = [];
    $providerFiles = array_combine($catalogue->providers(), array_map(
        static fn (string $class): string => (string) (new ReflectionClass($class))->getFileName(),
        $catalogue->providers(),
    ));

    foreach ($catalogue->sourceRoots() as $directory) {
        foreach (OwnersCatalogue::phpFiles($directory) as $file) {
            if (! str_ends_with($file, 'ServiceProvider.php')) {
                continue;
            }
            $tree = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            $calls = (new NodeFinder)->find($tree, static fn (Node $node): bool => $node instanceof Node\Expr\StaticCall
                && $node->class instanceof Node\Name && $node->class->toString() === Plugins::class
                && $node->name instanceof Node\Identifier && $node->name->toString() === 'module');

            foreach ($calls as $call) {
                $plugin = $call->args[1]->value;
                expect($plugin)->toBeInstanceOf(Node\Expr\ClassConstFetch::class);
                $pluginClass = $plugin->class->toString();
                $provider = array_search($file, $providerFiles, true);
                expect($provider)->not->toBeFalse('Module provider is missing from discovery: '.$file);
                $found[$provider] = (new $pluginClass)->manifest()->id;
            }
        }
    }
    $declared = AllModulesProvider::moduleProviders();
    ksort($found);
    ksort($declared);

    expect($found)->not->toBe([])->toBe($declared);
});

test('package harness activates exactly the mapped providers it installs', function (): void {
    $providers = array_keys(AllModulesProvider::moduleProviders());
    $case = new class('module-map') extends PackageTestCase
    {
        protected function chatomProviders(): array
        {
            return [ChatomServiceProvider::class, ...array_keys(AllModulesProvider::moduleProviders())];
        }
    };
    $application = new Application(sys_get_temp_dir());
    $application->instance('config', new Repository);
    $actual = (new ReflectionMethod($case, 'getPackageProviders'))->invoke($case, $application);

    expect($actual)->toBe([ChatomServiceProvider::class, ...$providers])
        ->and($application['config']->get('chatom.modules'))->toBe(array_values(AllModulesProvider::moduleProviders()));
});

test('bootstrap reads providers from all package manifests with core first', function (): void {
    $root = sys_get_temp_dir().'/chatom-provider-manifests-'.bin2hex(random_bytes(8));
    $files = new Filesystem;

    try {
        foreach (['attachments' => ['Fixture\\AttachmentProvider'], 'core' => ['Fixture\\CoreProvider'], 'testkit' => [], 'poll' => ['Fixture\\PollProvider', 'Fixture\\CoreProvider']] as $slug => $providers) {
            $files->ensureDirectoryExists($root.'/packages/'.$slug);
            $files->put($root.'/packages/'.$slug.'/composer.json', json_encode(['extra' => ['laravel' => ['providers' => $providers]]], JSON_THROW_ON_ERROR));
        }

        expect(HostApplication::packageProviders($root))->toBe(['Fixture\\CoreProvider', 'Fixture\\AttachmentProvider', 'Fixture\\PollProvider']);
    } finally {
        $files->deleteDirectory($root);
    }
});
