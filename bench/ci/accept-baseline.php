<?php

declare(strict_types=1);

/** Explicit, evidence-based ceiling classification of the accepted revision, persisted only to this runner's profile. */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\ResultFile;

[$script, $directory, $path, $side] = $argv;
$host = HostProfile::read($path);
$data = ResultFile::read($path);
foreach (ProfileCatalog::load()->all() as $entry) {
    $result = ResultFile::read($directory.'/'.$entry['id'].'.json');
    ResultFile::assertValid($result);

    if ($host->resultViolations($result) !== []) {
        throw new RuntimeException('Nightly result belongs to another host.');
    }

    // Candidate overload never relaxes a previously healthy base profile.
    if ($side !== 'base') {
        continue;
    }
    foreach ($result['reps'] as $rep) {
        $calls = $rep['ops'] + $rep['errors'];

        if ($calls <= 0) {
            throw new RuntimeException('A baseline with no successful or failed operations is incomplete.');
        }

        if ($rep['errors'] / $calls > 0.01 || $rep['dropped'] > 0) {
            $reason = 'Accepted revision reached this host limit: errors or dropped work in the saved baseline repetitions.';
            $data['profiles'][$entry['id']] = ['mode' => 'ceiling', 'reason' => $reason];
            echo '::warning::'.$entry['id'].': '.$reason."\n";
        }
    }
}
HostProfile::fromArray($data)->write($path);
