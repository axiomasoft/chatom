<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaComponentInputs;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Support\Arr;
use LogicException;

/**
 * The only runtime reader of the framework config repository (besides ServiceProvider::register()).
 * Collects the registered sections, the config roots they read and the CompileContext, then either
 * hydrates the fingerprint-matching cache or compiles.
 */
final readonly class DefinitionsLoader
{
    public function __construct(
        private Application $app,
        private SectionCompiler $sections = new SectionCompiler,
    ) {}

    public function load(): RuntimeDefinitions
    {
        [$compiled, $roots, $context, $components, $fingerprint] = $this->prepare();

        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            return ConfigurationCompiler::build($compiled, $context, $components);
        }

        return $this->cache()->read($fingerprint) ?? ConfigurationCompiler::build($compiled, $context, $components);
    }

    /**
     * Compile from the live config with dotted-path overrides, without changing the config or the cache.
     *
     * @param  array<string, mixed>  $overrides  e.g. ['chatom.ids.default' => 'ulid']
     */
    public function compileWith(array $overrides): RuntimeDefinitions
    {
        [$compiled, , $context, $components] = $this->prepare($overrides);

        return ConfigurationCompiler::build($compiled, $context, $components);
    }

    /** Compile from the live config and write the cache (chatom:optimize). */
    public function optimize(): RuntimeDefinitions
    {
        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            throw new LogicException('Cannot cache definitions with unsafe pipeline overrides.');
        }
        [$compiled, , $context, $components, $fingerprint] = $this->prepare();
        $definitions = ConfigurationCompiler::build($compiled, $context, $components);
        $this->cache()->write($definitions, $fingerprint);

        return $definitions;
    }

    public function cache(): DefinitionsCache
    {
        return new DefinitionsCache($this->app->bootstrapPath('cache/chatom.php'));
    }

    /**
     * The one preparation path of load() and optimize(): stage 1 and schema component materialization run
     * before the cache lookup; a cached stage 2 is never repeated.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{CompiledSections, array<string, mixed>, CompileContext, list<SchemaComponent>, string}
     */
    private function prepare(array $overrides = []): array
    {
        [$sections, $roots, $context] = $this->inputs();
        foreach ($overrides as $path => $value) {
            Arr::set($roots, $path, $value);
        }
        $compiled = $this->sections->compile($sections, $roots, $context);
        $codec = new DefinitionsCodec;
        $components = [];
        foreach (LegacyRegistration::schemaComponents($this->app) as $class) {
            // The companion factory only receives the compiled sections; its result is codec-safe pure data.
            $component = $this->app->makeWith($class, ['sections' => $compiled]);

            if (! $component instanceof SchemaComponent) {
                throw new LogicException('Invalid schema component '.$class);
            }
            $copy = $codec->decode($codec->encode($component, 'schema-components.'.$class));

            if ($copy != $component) {
                throw new LogicException('Schema component does not round-trip: '.$class);
            }
            $components[] = $copy;
        }
        $fingerprint = DefinitionsCache::fingerprint(
            $roots,
            array_map(static fn (ConfigSection $s): string => $s::class, $sections),
            $context,
            SchemaComponentInputs::fingerprintPayload($components, $codec),
        );

        return [$compiled, $roots, $context, $components, $fingerprint];
    }

    /** @return array{list<ConfigSection>, array<string, mixed>, CompileContext} */
    private function inputs(): array
    {
        /** @var list<ConfigSection> $sections */
        $sections = iterator_to_array($this->app->tagged(SectionRegistrar::TAG), false);
        $config = $this->app->make('config');
        $roots = [];
        foreach ($sections as $section) {
            $root = explode('.', $section->key())[0];
            $roots[$root] ??= $config->get($root, []);
        }
        $connections = $config->get('database.connections', []);
        $identities = $prefixes = [];
        foreach (is_array($connections) ? $connections : [] as $name => $connection) {
            $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
            $identities[(string) $name] = ConnectionIdentity::of((string) $name, $connection);
            $prefixes[(string) $name] = (string) ($connection['prefix'] ?? '');
        }
        $context = new CompileContext(
            environment: (string) $this->app->environment(),
            defaultConnection: (string) $config->get('database.default', ''),
            connections: is_array($connections) ? array_map(strval(...), array_keys($connections)) : [],
            userModelFallback: is_string($model = $config->get('auth.providers.users.model')) ? $model : null,
            allowUnsafe: filter_var($config->get('chatom.unsafe.allow_in_production', false), FILTER_VALIDATE_BOOL),
            providedFeatures: LegacyRegistration::providedFeatures($this->app),
            stages: LegacyRegistration::stages($this->app),
            unsafePipelineReplacements: $this->app->bound(UnsafePipelineOverrides::class) ? $this->app->make(UnsafePipelineOverrides::class)->replacements() : [],
            connectionIdentities: $identities,
            connectionPrefixes: $prefixes,
        );

        return [$sections, $roots, $context];
    }
}
