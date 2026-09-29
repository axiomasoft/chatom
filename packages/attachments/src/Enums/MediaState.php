<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

use Chatom\Attributes\Spi;

/**
 * Attachment blob lifecycle (D23 MEDIA-STATE). A message-visible reference
 * exists only in {@see self::Finalized}.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum MediaState: string
{
    case Staging = 'staging';
    case Validated = 'validated';
    case Finalized = 'finalized';
    case Failed = 'failed';
    case Deleted = 'deleted';
}
