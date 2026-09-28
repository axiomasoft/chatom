<?php

declare(strict_types=1);

namespace Chatom\Configuration\Exceptions;

/**
 * Raised when a compiled space (or other frozen definition) is mutated. The
 * builder surface stays public for compiler input; after freeze the snapshot
 * copy is immutable for that configuration generation.
 */
final class FrozenDefinitionException extends InvalidConfigurationException {}
