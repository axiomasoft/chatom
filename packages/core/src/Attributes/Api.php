<?php

declare(strict_types=1);

namespace Chatom\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Application API: a type an application calls or receives. Covered by the strict SemVer promise of the
 * major version; changes are listed in the "Application API" section of the changelog.
 */
#[Api(since: '1.0')]
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Api
{
    public function __construct(public string $since)
    {
        if (preg_match('/^\d+\.\d+$/', $since) !== 1) {
            throw new InvalidArgumentException("Api since [{$since}] must be MAJOR.MINOR.");
        }
    }
}
