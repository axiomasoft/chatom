<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Uses the trait but belongs to the default space: it would write to the default attachments table. */
final class DefaultSpaceAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'default';

    protected string $chatomEntity = 'attachments';
}
