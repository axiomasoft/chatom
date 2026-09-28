<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised by the extension action round-trip (Slice 6a) when the targeted instance
 * cannot be acted on: the document carries no `extension` node with the given
 * instanceId, or a stateful kind is missing its child row (a row a send/edit should
 * always have created — an error state, never silently created here). The HTTP
 * layer maps this to 404, symmetric with MessageNotFoundException.
 */
final class ExtensionInstanceNotFoundException extends ChatomException {}
