<?php

declare(strict_types=1);

namespace Acme\Demo;

use Acme\Core\Plugin;

final class DemoPlugin implements Plugin
{
    public const string ID = 'acme.demo';
}
