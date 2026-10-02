<?php

declare(strict_types=1);

return [
    'unsafe_unbounded' => false,
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => ['default' => 25 * 1024 * 1024],
    // Replace only the models you extend; unlisted entities keep the built-in models.
    'models' => [],
];
