<?php

declare(strict_types=1);

namespace Chatom\Attachments\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Plugins\Legacy\ProvidesErrorCode;

/**
 * Raised when an attachment exceeds the configured size limit. Carries both the
 * allowed and the actual size (in bytes) for the response (mapped to 413).
 */
final class AttachmentTooLargeException extends ChatomException implements ProvidesErrorCode
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly int $actualBytes,
        string $message = '',
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Attachment of {$actualBytes} bytes exceeds the limit of {$maxBytes} bytes.",
        );
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function actualBytes(): int
    {
        return $this->actualBytes;
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::AttachmentTooLarge;
    }
}
