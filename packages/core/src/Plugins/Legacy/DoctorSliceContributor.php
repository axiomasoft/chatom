<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Attributes\Spi;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Space;

/** @internal Temporary seam; replaced by the plugin registrar. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface DoctorSliceContributor
{
    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array;

    public function sliceCode(): string;
}
