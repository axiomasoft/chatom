<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class ContentFilterSettings
{
    /**
     * @param  list<string>  $blocklist
     */
    public function __construct(
        public array $blocklist,
    ) {}

}
