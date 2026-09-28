<?php

declare(strict_types=1);

namespace Chatom\Documents\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised by the extension action round-trip (Slice 6a) when an action is posted to
 * an extension instance whose registered definition is NOT interactive (it declares
 * no handler). A render-only node (a static map, a link card) has no server-side
 * action contract, so the endpoint rejects the request rather than inventing one.
 * The HTTP layer maps this to 422 (the request is well-formed but unprocessable for
 * this extension kind).
 */
final class ExtensionNotInteractiveException extends ChatomException {}
