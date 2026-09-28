<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Requests;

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

        if ($maxKilobytes > 0) {
            $rules[] = "max:{$maxKilobytes}";
        }

        return [
            'file' => $rules,
        ];
    }

    /**
     * The global default size ceiling expressed in kilobytes for the `max:` rule,
     * or 0 (no rule) when the default is unbounded.
     */
    private function maxKilobytes(): int
    {
        /** @var array<string, int> $maxSize */
        $maxSize = config('chatom-attachments.max_size', []);

        $defaultBytes = (int) ($maxSize['default'] ?? 0);

        return $defaultBytes > 0 ? (int) ceil($defaultBytes / 1024) : 0;
    }
}
