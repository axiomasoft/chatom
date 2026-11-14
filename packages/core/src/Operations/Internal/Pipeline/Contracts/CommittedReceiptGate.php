<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

/** A receipt gate that fails closed for commands requiring an existing receipt. */
interface CommittedReceiptGate extends ReceiptGate {}
