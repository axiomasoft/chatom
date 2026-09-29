<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\PaginationLimits;

final class PaginationSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.pagination';
    }

    public function settingsClass(): string
    {
        return PaginationLimits::class;
    }

    public function compile(ConfigReader $config): PaginationLimits
    {
        $default = $config->int('default_limit', 50, 1, 1000);
        $max = $config->int('max_limit', 100, 1, 1000);

        if ($default > $max) {
            $config->fail('default_limit', 'must not exceed max_limit');
        }

        return new PaginationLimits($default, $max);
    }
}
