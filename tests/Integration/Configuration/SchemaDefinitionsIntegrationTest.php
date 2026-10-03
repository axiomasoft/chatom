<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsCache;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\LegacyBridge;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Tests\Fixtures\Schema\ClosureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

/**
 * Fixture applications use only spaces that own a prefix; the delivered forum space still relies on explicit
 * table names until the atomic B07-C baseline converts it. The companion components are replaced by the fixture
 * classes (registered through the LegacyBridge); the core and audit components are part of every graph.
 *
 * @param  list<class-string>  $classes
 */
function schemaFixtureLoader(array $classes = [FixtureComponent::class]): DefinitionsLoader
{
    config(['chatom.spaces' => []]);
    $bridge = LegacyBridge::declarations(app());
    foreach (array_keys($bridge) as $owner) {
        unset($bridge[$owner]['schema']);
    }

    if ($classes !== []) {
        $bridge['schema-fixture'] = ['schema' => $classes];
    }
    app()->instance('chatom.legacy.bridge', $bridge);

    return new DefinitionsLoader(app());
}

/** @return list<string> component ids besides the built-in core and audit components and the schema components of the installed plugins */
function fixtureComponentIds(RuntimeDefinitions $definitions): array
{
    return array_values(array_diff(array_keys($definitions->compiledSchema->components), ['core', 'audit', 'attachments', 'forum', 'poll']));
}

function cachedFingerprint(DefinitionsLoader $loader): string
{
    $loader->optimize();

    return (require $loader->cache()->path())['fingerprint'];
}

beforeEach(function (): void {
    $this->legacyBridge = LegacyBridge::declarations(app());
});

afterEach(function (): void {
    (new DefinitionsLoader(app()))->cache()->clear();
    // The Testbench teardown rolls the delivered step migrations back, so the delivered components must be back.
    app()->instance('chatom.legacy.bridge', $this->legacyBridge);
});

it('keeps legacy storage checks and compiles the delivered baseline components', function (): void {
    $definitions = app(RuntimeDefinitions::class);

    expect(array_keys($definitions->compiledSchema->components))->toContain('core', 'audit')
        ->and($definitions->schema)->toBeArray()->not->toBeEmpty()
        ->and($definitions->pipelines->pipelines)->not->toBeEmpty()
        ->and(array_keys($definitions->spaces->all()))->toContain('default', 'forum');
});

it('compiles registered components into a separate typed output and keeps reference rows and pipelines', function (): void {
    $definitions = schemaFixtureLoader()->optimize();

    expect(fixtureComponentIds($definitions))->toBe(['fixture'])
        ->and(array_keys($definitions->compiledSchema->components))->toContain('core', 'audit')
        ->and(array_map(static fn (object $step): string => $step->migration, $definitions->compiledSchema->plan('default')))->toContain('2026_10_01_000900_chatom_default_fixture_create_fixture')
        ->and($definitions->schema)->toBeArray()->not->toBeEmpty()
        ->and($definitions->pipelines->pipelines)->not->toBeEmpty();
});

it('materializes the connection prefix and identity from the effective Laravel URL', function (): void {
    $connection = config('database.connections.testing');

    try {
        config(['database.connections.testing' => [
            ...$connection,
            'host' => 'ignored.invalid',
            'database' => 'ignored_database',
            'url' => 'mysql://review@database/fixture_test?prefix=url_',
        ]]);
        $definitions = schemaFixtureLoader()->load();
        $space = $definitions->compiledSchema->space('default');
        expect($space->connectionPrefix)->toBe('url_')
            ->and($space->databaseTable('fixture'))->toBe('url_chatom_fixture');
    } finally {
        config(['database.connections.testing' => $connection]);
    }
});

it('hydrates both outputs and the pipelines from the optimized cache', function (): void {
    $loader = schemaFixtureLoader();
    $compiled = $loader->optimize();
    $data = require $loader->cache()->path();

    expect($data['format'])->toBe(DefinitionsCache::FORMAT)
        ->and($loader->cache()->read($data['fingerprint']))->toEqual($compiled)
        ->and($loader->load())->toEqual($compiled);
});

it('ignores the delivered cache formats before decoding', function (int $format): void {
    $loader = schemaFixtureLoader();
    $loader->optimize();
    $data = require $loader->cache()->path();
    file_put_contents($loader->cache()->path(), '<?php return '.var_export([...$data, 'format' => $format, 'definitions' => ['not' => 'decodable']], true).';');

    expect($loader->cache()->read($data['fingerprint']))->toBeNull()
        ->and($loader->load()->compiledSchema->components)->toHaveKey('fixture');
})->with([1, 2]);

it('misses the cache when registration, component state or connection inputs change', function (): void {
    $base = cachedFingerprint(schemaFixtureLoader());

    expect(cachedFingerprint(schemaFixtureLoader()))->toBe($base);

    app()->bind(FixtureComponent::class, static fn (): FixtureComponent => new FixtureComponent('fixture', ['fixture'], ['2026_10_01_000901_create_fixture' => FixtureStep::class]));
    expect(cachedFingerprint(schemaFixtureLoader()))->not->toBe($base);

    app()->offsetUnset(FixtureComponent::class);
    config(['database.connections.testing.prefix' => 'p_']);
    expect(cachedFingerprint(schemaFixtureLoader()))->not->toBe($base);

    config(['database.connections.testing.prefix' => '']);
    expect(cachedFingerprint(schemaFixtureLoader([])))->not->toBe($base);
});

it('rejects a component holding a closure and a non-component class before any cache lookup', function (): void {
    $loader = schemaFixtureLoader();
    $loader->optimize();

    app()->bind(ClosureComponent::class, static fn (): ClosureComponent => new ClosureComponent(static fn (): bool => true));
    expect(fn () => schemaFixtureLoader([ClosureComponent::class])->load())->toThrow(LogicException::class);

    expect(fn () => schemaFixtureLoader([stdClass::class])->load())->toThrow(InvalidPluginGraphException::class, 'PLUGIN_INVALID_CONTRIBUTION');
});

it('registers a component class once and refuses registration after definitions are resolved', function (): void {
    app()->instance('chatom.legacy.bridge', ['schema-fixture' => ['schema' => [FixtureComponent::class]]]);

    LegacyRegistration::schemaComponent(app(), FixtureComponent::class);
    expect(LegacyRegistration::schemaComponents(app()))->toBe([FixtureComponent::class])
        ->and(fn () => LegacyRegistration::schemaComponent(app(), ClosureComponent::class))
        ->toThrow(LogicException::class, 'Schema components must register before definitions are resolved.');
});

it('does not inherit the registration list in a new application', function (): void {
    app()->instance('chatom.legacy.bridge', ['schema-fixture' => ['schema' => [FixtureComponent::class]]]);

    $current = app();

    try {
        expect(LegacyRegistration::schemaComponents(new Application(sys_get_temp_dir())))->toBe([]);
    } finally {
        // A new Application makes itself the global container; the Testbench teardown must find the test application.
        Container::setInstance($current);
    }
});
