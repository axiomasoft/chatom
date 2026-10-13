<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces\Bound;

use Chatom\Attachments\Models\Attachment;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space attachments model of the "beta" fixture space (feasibility D10): the generated-subclass shape of chatom:make-space. */
final class BetaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'attachments';
}
