<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

/**
 * Attachment blob lifecycle (D23 MEDIA-STATE). A message-visible reference
 * exists only in {@see self::Finalized}.
 */
enum MediaState: string
{
    case Staging = 'staging';
    case Validated = 'validated';
    case Finalized = 'finalized';
    case Failed = 'failed';
    case Deleted = 'deleted';
}
