<?php

declare(strict_types=1);

namespace Chatom\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Extension SPI: a type a plugin implements (IMPLEMENT) or calls (CALL). Strict SemVer, own changelog
 * section. Adding a method to an IMPLEMENT type breaks every implementation, so it only happens in a major;
 * a minor extends the SPI with a new, separate interface instead.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Spi
{
    public const string IMPLEMENT = 'implement';

    public const string CALL = 'call';

    public function __construct(public string $kind, public string $since)
    {
        if ($kind !== self::IMPLEMENT && $kind !== self::CALL) {
            throw new InvalidArgumentException("Spi kind [{$kind}] must be Spi::IMPLEMENT or Spi::CALL.");
        }

        if (preg_match('/^\d+\.\d+$/', $since) !== 1) {
            throw new InvalidArgumentException("Spi since [{$since}] must be MAJOR.MINOR.");
        }
    }
}
