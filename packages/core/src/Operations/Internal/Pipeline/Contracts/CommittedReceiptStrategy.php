<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

/** A receipt strategy whose replay path is a read-only projection. */
interface CommittedReceiptStrategy extends ReceiptStrategy {}
