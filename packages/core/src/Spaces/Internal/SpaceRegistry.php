<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Space;

/**
 * The central registry of resolved spaces (F6): one place that owns every Space
 * value object keyed by its id. Providers (FQCN from config) are resolved into
 * spaces here; consumers look a space up by name. Held as a container singleton;
 * compiled hydration happens via ConfigurationCompiler (fromConfig() is the
 * public adapter over that compiler).
 */
final class SpaceRegistry
{
    /**
     * @var array<string, Space>
     */
    private array $spaces = [];

    public function register(Space $space): void
    {
        $this->spaces[$space->getId()] = $space;
    }

    public function registerProvider(ChatSpaceProvider $provider): void
    {
        $this->register($provider->resolve());
    }

    /**
     * Build a registry from a list of provider FQCN plus the default provider.
     * The default is registered first so an explicit space may override it.
     *
     * @param  array<int, class-string<ChatSpaceProvider>>  $providerClasses
     * @param  class-string<ChatSpaceProvider>  $defaultClass
     */
    public static function fromConfig(array $providerClasses, string $defaultClass): self
    {
        $config = config('chatom', []);
        $config['spaces'] = $providerClasses;
        $config['default_space'] = $defaultClass;

        return ConfigurationCompiler::compile($config)->spaces;
    }

    public function get(string $name): Space
    {
        return $this->spaces[$name]
            ?? throw UnknownSpaceException::forMessage("Unknown chatom space [{$name}].");
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->spaces);
    }

    /**
     * @return array<string, Space>
     */
    public function all(): array
    {
        return $this->spaces;
    }

    public function default(): Space
    {
        return $this->get('default');
    }
}
