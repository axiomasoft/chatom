<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal;

use Chatom\Attachments\Models\Attachment;

/** N2: core imports a module. */
final class InjectedModuleImport
{
    public function first(): ?Attachment
    {
        return null;
    }
}
