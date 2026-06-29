<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Attachments;

use Chatom\Exceptions\ChatomException;

/**
 * Raised when an upload is attempted against a channel whose panel has the
 * 'attachments' feature turned off. A configuration/contract refusal rather than
 * a per-file rejection, so it is distinct from AttachmentTooLargeException and
 * MessageRejectedException; the renderer maps it to 422 (attachments_disabled).
 */
final class AttachmentsDisabledException extends ChatomException {}
