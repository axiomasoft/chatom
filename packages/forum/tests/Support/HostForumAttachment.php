<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The per-space file model a host scaffolds with `chatom:make-space forum --entities-only`. */
final class HostForumAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'forum';

    protected string $chatomEntity = 'attachments';
}
