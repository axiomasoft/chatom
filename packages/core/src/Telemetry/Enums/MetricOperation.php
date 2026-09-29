<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Chatom\Attributes\Spi;

/**
 * Closed operation labels for SIG-SEND-OUTCOME (P04 ReceiptDiagnostics).
 *
 * @api
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum MetricOperation: string
{
    case MessageSend = 'message.send';
    case ExtensionAct = 'extension.act';
    case Other = 'other';

    public static function fromOperation(string $operation): self
    {
        return self::tryFrom($operation) ?? self::Other;
    }
}
