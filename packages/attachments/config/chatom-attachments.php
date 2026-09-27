<?php

declare(strict_types=1);
use Chatom\Attachments\Models\Attachment;

return [
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => ['default' => 25 * 1024 * 1024],
    'models' => ['attachment' => Attachment::class],
    'table_names' => ['attachments' => 'chatom_attachments'],
];
