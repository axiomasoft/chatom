<?php

declare(strict_types=1);

namespace Chatom\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Extension SPI: a type a plugin implements (SpiKind::Implement) or calls (SpiKind::Call). Strict SemVer, own changelog
 * section. Adding a method to an Implement type breaks every implementation, so it only happens in a major;
 * a minor extends the SPI with a new, separate interface instead.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Spi
{
    public function __construct(public SpiKind $kind, public string $since)
    {
        if (preg_match('/^\d+\.\d+$/', $since) !== 1) {
            throw new InvalidArgumentException("Spi since [{$since}] must be MAJOR.MINOR.");
        }
    }
}
