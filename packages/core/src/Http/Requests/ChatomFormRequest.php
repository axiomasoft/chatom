<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Chatom\Attributes\Spi;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Http\Internal\Contract\HttpError;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Package FormRequests share the `{error, message, errors}` validation body so
 * 422 is never a second envelope (D13 / D22).
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
abstract class ChatomFormRequest extends FormRequest
{
    protected function failedValidation(Validator $validator): void
    {
        HttpError::validation(
            errors: array_map(array_values(...), $validator->errors()->toArray()),
            message: (bool) ($message = $validator->errors()->first()) ? $message : 'The given data was invalid.',
        );
    }

    protected function failedAuthorization(): void
    {
        HttpError::abort(ErrorCode::ActionNotAllowed, 'This action is unauthorized.');
    }
}
