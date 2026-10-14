<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated\Crm;

use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space mentions model of the populated crm space: the generated-subclass shape of chatom:make-space. */
final class CrmMention extends Mention
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'mentions';
}
