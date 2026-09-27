<?php

declare(strict_types=1);

// Audit probe: no Laravel, database, container boot, or product writes.
// The empty SPI stub isolates compatibility with the REAL OperationTransactions interface.
namespace Chatom\Spaces\Contracts {
    interface SpaceTransactions {}
}

namespace {
    $root = dirname(__DIR__).'/P06-design/code/packages/core/src/';
    require $root.'Operations/Internal/Pipeline/Contracts/OperationTransactions.php';
    require $root.'Spaces/Internal/Services/ConnectionSpaceTransactions.php';
}
