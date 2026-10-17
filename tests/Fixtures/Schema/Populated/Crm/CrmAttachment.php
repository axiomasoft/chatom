<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space attachments model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'attachments';
}
