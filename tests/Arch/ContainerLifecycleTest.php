<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Tests\Lifecycle\CapturesRequest;
use Chatom\Tests\Lifecycle\CapturesScoped;
use Chatom\Tests\TestCase;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

uses(TestCase::class);

/** @return list<string> */
function lifecycleSingletonCaptures(Application $app): array
{
    $forbidden = [
        Request::class,
        Repository::class,
        Container::class,
        Guard::class,
        Factory::class,
        Session::class,
    ];
    $scoped = (fn (): array => $this->scopedInstances)->call($app);
    $violations = [];

    foreach ($app->getBindings() as $abstract => $binding) {
        if (! $binding['shared'] || in_array($abstract, $scoped, true) || (! str_starts_with($abstract, 'Chatom\\') && ! str_starts_with($abstract, 'chatom.'))) {
            continue;
        }
        $class = $app->make($abstract)::class;
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $types = $type instanceof ReflectionNamedType ? [$type] : ($type?->getTypes() ?? []);
            foreach ($types as $type) {
                $name = $type->getName();

                if (str_starts_with($name, 'Illuminate\\Session\\') || array_any($forbidden, static fn (string $forbidden): bool => is_a($name, $forbidden, true))) {
                    $violations[] = "{$abstract}: {$class}::__construct(\${$parameter->getName()}) captures {$name}";
                }
            }
        }
    }
    sort($violations);

    return array_values(array_unique($violations));
}

/** @return list<string> */
function lifecycleStaticProperties(string $root): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $finder = new NodeFinder;
    $violations = [];
    foreach ([...glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [], ...glob($root.'/packages/core/modules/*/src', GLOB_ONLYDIR) ?: []] as $src) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach ($finder->findInstanceOf($parser->parse((string) file_get_contents($file->getPathname())) ?? [], Property::class) as $property) {
                if (! $property->isStatic()) {
                    continue;
                }
                foreach ($property->props as $prop) {
                    // The test-only recorder holds definitions and successful operation ids,
                    // resets at each scenario, and never captures a request or runtime service.
                    if (substr($file->getPathname(), strlen($root) + 1) === 'packages/testkit/src/OpenApiResponse.php'
                        && in_array($prop->name->toString(), ['operations', 'covered'], true)) {
                        continue;
                    }

                    // Test harness only: the schema fingerprint a process migrated once for its RefreshDatabase suites.
                    if (substr($file->getPathname(), strlen($root) + 1) === 'packages/testkit/src/PackageTestCase.php'
                        && $prop->name->toString() === 'migratedSchema') {
                        continue;
                    }
                    $violations[] = substr($file->getPathname(), strlen($root) + 1).':'.$property->getStartLine().' static $'.$prop->name->toString();
                }
            }
        }
    }
    sort($violations);

    return $violations;
}

it('keeps lifecycle dependencies out of package singletons', function (): void {
    expect(lifecycleSingletonCaptures($this->app))->toBe([]);
});

/** @return list<string> */
function lifecycleSingletonScopedCaptures(Application $app): array
{
    $scoped = (fn (): array => $this->scopedInstances)->call($app);
    $scopedClasses = array_map(static fn (string $abstract): string => $app->make($abstract)::class, $scoped);
    $violations = [];
    foreach ($app->getBindings() as $abstract => $binding) {
        if (! $binding['shared'] || in_array($abstract, $scoped, true) || (! str_starts_with($abstract, 'Chatom\\') && ! str_starts_with($abstract, 'chatom.'))) {
            continue;
        }
        $seen = new SplObjectStorage;
        $walk = function (mixed $value, string $path) use (&$walk, $seen, $scopedClasses, &$violations): void {
            if (is_array($value)) {
                foreach ($value as $key => $member) {
                    $walk($member, $path.'['.$key.']');
                }

                return;
            }

            if (! is_object($value) || ! str_starts_with($value::class, 'Chatom\\') || $seen->contains($value)) {
                return;
            }
            $seen->attach($value);

            if (in_array($value::class, $scopedClasses, true)) {
                $violations[] = $path.' captures scoped '.$value::class;

                return;
            }
            foreach ((new ReflectionObject($value))->getProperties() as $property) {
                if (! $property->isStatic() && $property->isInitialized($value)) {
                    $walk($property->getValue($value), $path.'->'.$property->getName());
                }
            }
        };
        $walk($app->make($abstract), $abstract);
    }
    sort($violations);

    return $violations;
}

it('keeps scoped dependencies out of singleton object graphs', function (): void {
    expect(lifecycleSingletonScopedCaptures($this->app))->toBe([]);
    require_once __DIR__.'/fixtures/lifecycle/CapturesScoped.php';
    $this->app->singleton(CapturesScoped::class);
    expect(lifecycleSingletonScopedCaptures($this->app))->toBe([
        'Chatom\\Tests\\Lifecycle\\CapturesScoped->manager captures scoped Chatom\\ChatManager',
    ]);
});

it('shares immutable definitions and resets the driver cache per scope', function (): void {
    ChatomConfig::override(['chatom.drivers.presence' => 'array', 'chatom.plugins.disabled' => ['chatom.presence']]);
    $definitions = $this->app->make(RuntimeDefinitions::class);
    $manager = $this->app->make(ChatManager::class);
    $driver = $manager->presenceStore();
    $driver->touch('lifecycle:first', 60);
    expect($manager->presenceStore())->toBe($driver);

    $this->app->forgetScopedInstances();

    expect($this->app->make(RuntimeDefinitions::class))->toBe($definitions)
        ->and($this->app->make(ChatManager::class) !== $manager)->toBeTrue()
        ->and($this->app->make(ChatManager::class)->presenceStore()->exists('lifecycle:first'))->toBeFalse()
        ->and($this->app->isShared(IdStrategySettings::class))->toBeFalse();

    foreach ($this->app->tagged(SectionRegistrar::TAG) as $section) {
        expect($this->app->isShared($section->settingsClass()))->toBeFalse();
    }
});

it('has no static properties in package source', function (): void {
    expect(lifecycleStaticProperties(dirname(__DIR__, 2)))->toBe([]);
});

it('registers companion driver factories on every new scope', function (): void {
    $manager = $this->app->make(ChatManager::class);
    $driver = $manager->presenceStore('cache');

    $this->app->forgetScopedInstances();

    $nextManager = $this->app->make(ChatManager::class);
    expect($nextManager !== $manager)->toBeTrue()
        ->and($nextManager->presenceStore('cache')::class)->toBe($driver::class)
        ->and($nextManager->presenceStore('cache') !== $driver)->toBeTrue();
});

it('detects singleton request capture and static properties exactly', function (): void {
    require_once __DIR__.'/fixtures/lifecycle/CapturesRequest.php';
    $before = lifecycleSingletonCaptures($this->app);
    $this->app->singleton(CapturesRequest::class);

    expect(array_values(array_diff(lifecycleSingletonCaptures($this->app), $before)))->toBe([
        'Chatom\\Tests\\Lifecycle\\CapturesRequest: Chatom\\Tests\\Lifecycle\\CapturesRequest::__construct($request) captures Illuminate\\Http\\Request',
    ])->and(lifecycleStaticProperties(__DIR__.'/fixtures/lifecycle'))->toBe([
        'packages/demo/src/Memo.php:7 static $cache',
    ]);
});
