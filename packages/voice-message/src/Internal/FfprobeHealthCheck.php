<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Space;
use Symfony\Component\Process\ExecutableFinder;

/** `chatom:doctor` slice: voice-message uploads need `ffprobe` to measure the duration. */
final class FfprobeHealthCheck implements HealthCheck
{
    public function code(): string
    {
        return 'voice-message.ffprobe';
    }

    public function slice(Space $space): array
    {
        $binary = (new ExecutableFinder)->find('ffprobe');
        $findings = [];

        if ($binary === null) {
            $findings[] = new DoctorFinding(
                code: 'VOICE-FFPROBE-001',
                severity: 'warning',
                slice: $this->code(),
                message: 'ffprobe was not found; voice-message uploads cannot be probed for their duration and are rejected.',
                remediation: 'Install ffmpeg (ffprobe) on the host that serves uploads and make it available on PATH.',
            );
        }

        return [$findings, ['ffprobe' => $binary !== null]];
    }
}
