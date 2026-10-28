<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/** Opt-in for health checks that can run without the space's database connection. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ConnectionIndependentHealthCheck extends HealthCheck {}
