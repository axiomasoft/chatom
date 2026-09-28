<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Requests\Concerns;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Http\Internal\Contract\EntityTag;
use Chatom\Http\Internal\Contract\HttpError;

/**
 * Merge `If-Match` into the body `revision` field so HTTP and the domain share
 * one expected-revision clock (D14).
 */
trait ReadsExpectedRevision
{
    protected function prepareForValidation(): void
    {
        $fromHeader = EntityTag::revisionFromIfMatch($this->headers->get('If-Match'));

        if ($fromHeader !== null && ! $this->exists('revision')) {
            $this->merge(['revision' => $fromHeader]);
        }
    }

    public function expectedRevision(): int
    {
        $body = (int) $this->validated('revision');
        $fromHeader = EntityTag::revisionFromIfMatch($this->headers->get('If-Match'));

        if ($fromHeader !== null && $fromHeader !== $body) {
            HttpError::abort(ErrorCode::StaleRevision, 'If-Match does not match the revision field.');
        }

        return $body;
    }
}
