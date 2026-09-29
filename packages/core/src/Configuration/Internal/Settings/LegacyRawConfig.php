<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

/** @internal P05.1 bridge; replaced by typed core settings in P05.2. */
final readonly class LegacyRawConfig
{
    /** @param array<string, mixed> $config */
    public function __construct(public array $config) {}
}
