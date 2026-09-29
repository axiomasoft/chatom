<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
use Chatom\Plugins\LegacyRegistration;
use Illuminate\Contracts\Foundation\Application;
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
        [$sections, $roots, $context] = $this->inputs();
        $fingerprint = DefinitionsCache::fingerprint($roots, array_map(static fn (ConfigSection $s): string => $s::class, $sections), $context);

        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            return $this->compile($sections, $roots, $context);
        }

        return $this->cache()->read($fingerprint) ?? $this->compile($sections, $roots, $context);
    }

    /** Compile from the live config and write the cache (chatom:optimize). */
    public function optimize(): RuntimeDefinitions
    {
        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            throw new LogicException('Cannot cache definitions with unsafe pipeline overrides.');
        }
        [$sections, $roots, $context] = $this->inputs();
        $definitions = $this->compile($sections, $roots, $context);
        $this->cache()->write($definitions, DefinitionsCache::fingerprint($roots, array_map(static fn (ConfigSection $s): string => $s::class, $sections), $context));

        return $definitions;
    }

    public function cache(): DefinitionsCache
    {
        return new DefinitionsCache($this->app->bootstrapPath('cache/chatom.php'));
    }

    /**
     * @param  list<ConfigSection>  $sections
     * @param  array<string, mixed>  $roots
     */
    private function compile(array $sections, array $roots, CompileContext $context): RuntimeDefinitions
    {
        $compiled = $this->sections->compile($sections, $roots, $context);

        return ConfigurationCompiler::build($compiled, $context);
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
        $context = new CompileContext(
            environment: (string) $this->app->environment(),
            defaultConnection: (string) $config->get('database.default', ''),
            connections: is_array($connections) ? array_map(strval(...), array_keys($connections)) : [],
            userModelFallback: is_string($model = $config->get('auth.providers.users.model')) ? $model : null,
            allowUnsafe: filter_var($config->get('chatom.unsafe.allow_in_production', false), FILTER_VALIDATE_BOOL),
            providedFeatures: LegacyRegistration::providedFeatures($this->app),
            stages: LegacyRegistration::stages($this->app),
            unsafePipelineReplacements: $this->app->bound(UnsafePipelineOverrides::class) ? $this->app->make(UnsafePipelineOverrides::class)->replacements() : [],
        );

        return [$sections, $roots, $context];
    }
}
