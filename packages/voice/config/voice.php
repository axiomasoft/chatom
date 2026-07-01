<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Waveform envelope
    |--------------------------------------------------------------------------
    |
    | How many peak buckets the voice probe distils a clip into for the
    | scrubbable renderer (slice 2b). We store a PEAK ENVELOPE — one normalized
    | 0..100 amplitude per bucket — never the raw PCM samples. A modest, fixed
    | bucket count keeps the meta compact and the client render trivial.
    |
    */

    'waveform' => [
        'peaks' => 64,

        /*
        | Hard cap (seconds) on how much audio the probe DECODES for the envelope.
        | Passed to ffmpeg as `-t`: ffmpeg decodes faster than realtime, so without
        | it a small, highly-compressed but hours-long upload would emit an unbounded
        | PCM stream that OOMs the synchronous upload worker. Peaks cover at most the
        | first `max_seconds` of an over-long clip (acceptable degradation). Set at or
        | above your longest allowed voice note (research target: a 2–5 min cap).
        */
        'max_seconds' => 300,
    ],

];
