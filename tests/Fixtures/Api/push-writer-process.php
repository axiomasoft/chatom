<?php

declare(strict_types=1);

// Controlled deployment writer RPC. The test host owns the database connection (including SQLite :memory:).
// A pre-upgrade process emits the historical default-zero membership write; the host applies its request.
$artifact = $argv[1];
$watermarkAware = $argv[2] === 'new';
$mode = $argv[3];
echo json_encode(['pid' => getmypid(), 'artifact_sha' => $artifact, 'watermark_aware' => $watermarkAware, 'mode' => $mode], JSON_THROW_ON_ERROR)."\n";
flush();
while (($line = fgets(STDIN)) !== false) {
    $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

    if ($request['command'] === 'drain') {
        echo json_encode(['drained' => true, 'pid' => getmypid(), 'open_requests' => 0], JSON_THROW_ON_ERROR)."\n";
        flush();
        exit(0);
    }
    echo json_encode(['notification_join_position' => $watermarkAware ? $request['locked_position'] : 0, 'captured_mode' => $mode], JSON_THROW_ON_ERROR)."\n";
    flush();
}
