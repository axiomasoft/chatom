<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when a slug is requested from the ExtensionRegistry that was never
 * registered (neither a preset nor a config-declared definition). The write
 * boundary maps this to a content rejection (extension_not_registered) so a
 * document may only carry registered extension slugs.
 */
final class UnknownExtensionException extends ChatomException {}
