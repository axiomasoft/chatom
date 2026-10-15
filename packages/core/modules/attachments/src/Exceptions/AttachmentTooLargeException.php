<?php

declare(strict_types=1);

namespace Chatom\Attachments\Exceptions;

use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Chatom\Attributes\Api;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when an attachment exceeds the configured size limit. Carries both the
 * allowed and the actual size (in bytes) for the response (mapped to 413).
 */
#[Api(since: '1.0')]
final class AttachmentTooLargeException extends ChatomException
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly int $actualBytes,
        string $message = '',
    ) {
        parent::__construct(
            AttachmentsErrorCode::TooLarge->value,
            AttachmentsErrorCode::TooLarge->category(),
            $message !== ''
                ? $message
                : "Attachment of {$actualBytes} bytes exceeds the limit of {$maxBytes} bytes.",
            ['max_bytes' => $maxBytes, 'actual_bytes' => $actualBytes],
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
}
