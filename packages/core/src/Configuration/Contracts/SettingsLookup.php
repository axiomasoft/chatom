<?php

declare(strict_types=1);

namespace Chatom\Configuration\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/** Read access to compiled settings while definitions are being built (space providers). */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SettingsLookup
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function get(string $class): object;
}
