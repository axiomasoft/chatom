<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Exceptions;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attributes\Api;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\VoiceMessage\Enums\VoiceMessageErrorCode;

/**
 * Raised when the server cannot HONESTLY measure a voice message's duration: the
 * `ffprobe` binary is missing, or it failed to parse the uploaded audio. Voice
 * duration is server-authoritative — the client is never trusted for it — so
 * rather than fabricate a number the upload is rejected outright. Configure a real
 * ffprobe (or bind a different AttachmentProbe) to enable voice uploads.
 */
#[Api(since: '1.0')]
final class MediaProbeUnavailableException extends ChatomException
{
    public static function binaryMissing(): self
    {
        return new self(
            VoiceMessageErrorCode::ProbeUnavailable->value,
            VoiceMessageErrorCode::ProbeUnavailable->category(),
            'Cannot probe voice attachment duration: the `ffprobe` binary was not found. '
            .'Install ffmpeg/ffprobe or bind a different '.AttachmentProbe::class.'.',
        );
    }

    public static function inputRejected(string $code): self
    {
        return new self(
            VoiceMessageErrorCode::ProbeUnavailable->value,
            VoiceMessageErrorCode::ProbeUnavailable->category(),
            $code,
        );
    }

    public static function probeFailed(string $reason): self
    {
        return new self(
            VoiceMessageErrorCode::ProbeUnavailable->value,
            VoiceMessageErrorCode::ProbeUnavailable->category(),
            "Cannot probe voice attachment duration: ffprobe failed ({$reason}). "
            .'Voice duration is server-authoritative and is never taken from the client.',
        );
    }
}
