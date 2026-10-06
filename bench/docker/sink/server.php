<?php

declare(strict_types=1);

/**
 * Webhook sink of the bench stand. `?mode=` selects the behaviour:
 *   fast (default) — 200 at once;
 *   slow           — 10% of requests (by the `webhook-id` header hash) wait two seconds;
 *   fail           — 10% of requests (same hash) answer 500.
 * The hash makes the choice deterministic per delivery, so retries of one delivery behave the same way.
 */
$mode = $_GET['mode'] ?? 'fast';
$unlucky = crc32((string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? '')) % 10 === 0;

if ($mode === 'slow' && $unlucky) {
    usleep(2_000_000);
}

if ($mode === 'fail' && $unlucky) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"ok":false}';

    return;
}

http_response_code(200);
header('Content-Type: application/json');
echo '{"ok":true}';
