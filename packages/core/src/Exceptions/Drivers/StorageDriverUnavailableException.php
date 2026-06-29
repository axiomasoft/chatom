<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Drivers;

use Chatom\Exceptions\ChatomException;

/**
 * Raised when an attachment binary cannot be stored because no real storage
 * driver is configured (the Null driver is active). Storage is an
 * infra-dependent feature: silently faking a locator would persist a reference
 * to bytes that were never written, so the core fails fast instead (F4).
 */
final class StorageDriverUnavailableException extends ChatomException {}
