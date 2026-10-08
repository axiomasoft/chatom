<?php

declare(strict_types=1);

// Executed inside the already running SeaweedFS bench app; does not seed or measure.
require getcwd().'/vendor/autoload.php';

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Bench\Results\ResultFile;
use Chatom\Bench\Results\SweepEvidence;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;

try {
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $disk = Storage::disk(resolve(AttachmentSettings::class)->disk);
    SweepEvidence::check(ResultFile::read($argv[1]), $disk->exists(...));
    echo "OK: command exit 0, pending 0 and every original staging blob absent.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
