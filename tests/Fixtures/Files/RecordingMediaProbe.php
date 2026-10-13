<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Http\UploadedFile;

/** A host probe that records the kinds it is called for and adds one fact. */
final class RecordingMediaProbe implements MediaProbe
{
    /** @var list<string> */
    public static array $kinds = [];

    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
    {
        self::$kinds[] = $kind->value;

        return $current->with('probed_by', 'recording');
    }
}
