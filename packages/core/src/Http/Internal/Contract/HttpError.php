<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Errors\Enums\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Package JSON error responses. Used by the exception renderer and by HTTP-only
 * contract rejections (limits, cursors, If-Match) that are not domain exceptions.
 */
final class HttpError
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public static function json(ErrorCode $code, string $message, array $extra = []): JsonResponse
    {
        return new JsonResponse(
            data: ['error' => $code->value, 'message' => $message, ...$extra],
            status: ErrorStatus::http($code->category()),
        );
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(array $errors, string $message = 'The given data was invalid.'): never
    {
        throw new HttpResponseException(new JsonResponse(
            data: [
                'error' => ErrorCode::ValidationFailed->value,
                'message' => $message,
                'errors' => $errors,
            ],
            status: ErrorStatus::http(ErrorCode::ValidationFailed->category()),
        ));
    }

    public static function abort(ErrorCode $code, string $message): never
    {
        throw new HttpResponseException(self::json($code, $message));
    }
}
