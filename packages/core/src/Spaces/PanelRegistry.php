<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Spaces\Exceptions\UnknownPanelException;

/**
 * The central registry of resolved panels (F6): one place that owns every Panel
 * value object keyed by its id. Providers (FQCN from config) are resolved into
 * panels here; consumers look a panel up by name. Held as a container singleton;
 * compiled hydration happens via ConfigurationCompiler (fromConfig() is the
 * public adapter over that compiler).
 */
final class PanelRegistry
{
    /**
     * @var array<string, Panel>
     */
    private array $panels = [];

    public function register(Panel $panel): void
    {
        $this->panels[$panel->getId()] = $panel;
    }

    public function registerProvider(ChatPanelProvider $provider): void
    {
        $this->register($provider->resolve());
    }

    /**
     * Build a registry from a list of provider FQCN plus the default provider.
     * The default is registered first so an explicit panel may override it.
     *
     * @param  array<int, class-string<ChatPanelProvider>>  $providerClasses
     * @param  class-string<ChatPanelProvider>  $defaultClass
     */
    public static function fromConfig(array $providerClasses, string $defaultClass): self
    {
        $config = config('chatom', []);
        $config['panels'] = $providerClasses;
        $config['default_panel'] = $defaultClass;

        return ConfigurationCompiler::compile($config)->panels;
    }

    public function get(string $name): Panel
    {
        return $this->panels[$name]
            ?? throw new UnknownPanelException("Unknown chatom panel [{$name}].");
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->panels);
    }

    /**
     * @return array<string, Panel>
     */
    public function all(): array
    {
        return $this->panels;
    }

    public function default(): Panel
    {
        return $this->get('default');
    }
}
