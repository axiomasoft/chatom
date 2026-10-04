<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

/**
 * An internal command that runs through an operation pipeline. The target space is fixed for the whole
 * run: a normalized copy that names another space is a pipeline violation.
 */
interface OperationCommand
{
    /** Space id the command targets; null = the default space. */
    public function targetSpace(): ?string;
}
