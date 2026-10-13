<?php

declare(strict_types=1);

namespace Chatom\Configuration\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/**
 * One typed slice of a package's configuration. compile() turns the raw array under key() into one
 * immutable settings object; the runtime never reads that array again. A section has no constructor
 * dependencies and performs no I/O: it may only read through the ConfigReader, so the result is a pure
 * function of the config tree and the CompileContext (which is what makes the definitions cache sound).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ConfigSection
{
    /**
     * Dotted path of the subtree this section reads: a whole file ('chatom-example'), a subtree
     * ('chatom.messages') or a file root read selectively ('chatom').
     */
    public function key(): string;

    /**
     * The settings object compile() returns; it is bound in the container under this class.
     *
     * @return class-string
     */
    public function settingsClass(): string;

    /**
     * Build the settings object. Report every problem through the reader (it aggregates them and the
     * compiler throws once); return a best-effort object even when a problem was reported.
     */
    public function compile(ConfigReader $config): object;
}
