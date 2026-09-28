<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Panel;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface DoctorSliceContributor
{
    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Panel $panel): array;

    public function sliceCode(): string;
}
