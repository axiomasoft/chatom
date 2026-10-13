<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces\Bound;

use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space attachments model of the "alpha" fixture space (feasibility D10): the generated-subclass shape of chatom:make-space. */
final class AlphaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'attachments';
}
