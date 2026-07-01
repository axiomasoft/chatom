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
    ],

];
