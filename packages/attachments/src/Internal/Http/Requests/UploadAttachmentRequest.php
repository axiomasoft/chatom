<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Requests;

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Http\Requests\ChatomFormRequest;

/**
 * Validates an attachment upload before it reaches AttachmentController: a single
 * required file. A cheap kilobyte ceiling is derived from the global default size
 * limit (chatom.attachments.max_size.default); the authoritative, space-aware and
 * per-type size/type check lives in AttachmentService (mirroring ValidateAttachments).
 */
final class UploadAttachmentRequest extends ChatomFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = ['required', 'file'];

        $maxKilobytes = $this->maxKilobytes();

        if ($maxKilobytes !== null) {
            $rules[] = "max:{$maxKilobytes}";
        }

        return [
            'file' => $rules,
        ];
    }

    /**
     * The global default size ceiling expressed in kilobytes for the `max:` rule,
     * or null (no rule) when the default is unbounded.
     */
    private function maxKilobytes(): ?int
    {
        $defaultBytes = resolve(AttachmentSettings::class)->maxSizeFor(null, 'default');

        return $defaultBytes === null ? null : (int) ceil($defaultBytes / 1024);
    }
}
