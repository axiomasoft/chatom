<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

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
     * @param  array<string, Space>  $spaces
     */
    public function __construct(private array $spaces = []) {}

    public function register(Space $space): void
    {
        $this->spaces[$space->getId()] = $space;
    }

    public function registerProvider(ChatSpaceProvider $provider): void
    {
        $this->register($provider->resolve());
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
