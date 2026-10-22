<?php

declare(strict_types=1);

namespace Acme\Demo\Enums;

enum DemoEvent: string
{
    case Made = 'widget.made';
}
