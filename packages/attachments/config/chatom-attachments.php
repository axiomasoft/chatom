<?php

declare(strict_types=1);
use Chatom\Attachments\Internal\Models\DefaultAttachment;

return [
    'unsafe_unbounded' => false,
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => ['default' => 25 * 1024 * 1024],
    'models' => ['attachment' => DefaultAttachment::class],
    'table_names' => ['attachments' => 'chatom_attachments'],
];
