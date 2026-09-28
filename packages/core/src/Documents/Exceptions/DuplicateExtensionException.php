<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when two extension definitions claim the same slug. The registry NEVER
 * silently overwrites a registered slug (last-write-wins is the documented
 * Mattermost pitfall): a collision is a configuration error surfaced loudly at
 * boot, not a quiet shadow of a built-in.
 */
final class DuplicateExtensionException extends ChatomException {}
