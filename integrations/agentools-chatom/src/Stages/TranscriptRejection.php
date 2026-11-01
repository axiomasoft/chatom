<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Stages;

use Chatom\Messages\Contracts\RejectionReason;

/** Fixed, content-free public reasons. */
final readonly class TranscriptRejection implements RejectionReason
{
    public function __construct(private string $reason) {}

    public function code(): string
    {
        $reason = in_array($this->reason, ['reserved_metadata', 'response_requires_new_message', 'private_fallback_forbidden',
            'untrusted_response', 'invalid_supersedes', 'source_unavailable'], true) ? $this->reason : 'invalid_transcript';

        return 'agentools.chatom.'.$reason;
    }
}
