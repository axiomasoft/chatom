<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Settings;

final readonly class VoiceWaveformSettings
{
    public function __construct(
        public int $peaks,
        public int $maxSeconds,
    ) {}

}
