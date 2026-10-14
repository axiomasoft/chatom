<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** The `acme` search, broadcast and push drivers; the host selects them with `chatom.drivers.<kind> = acme`. */
final readonly class BadgeDriverFactory implements DriverFactory
{
    public function make(Container $app, DriverKind $driverKind, string $driverName): object
    {
        return match ($driverKind) {
            DriverKind::Search => $app->make(BadgeSearchDriver::class),
            DriverKind::Broadcast => $app->make(BadgeBroadcastDriver::class),
            DriverKind::Push => $app->make(BadgePushDriver::class),
            default => throw new InvalidArgumentException("acme.badge offers no {$driverKind->value} driver [{$driverName}]."),
        };
    }
}
