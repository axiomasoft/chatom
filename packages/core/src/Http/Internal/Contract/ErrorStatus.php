<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Errors\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP status for a product error code. Status lives here, not on the domain
 * exception. 412 is the failed D14 revision/If-Match precondition; 409 is a
 * distinct committed-state conflict (fingerprint, duplicate, frozen).
 */
final class ErrorStatus
{
    public static function http(ErrorCode $code): int
    {
        return match ($code) {
            ErrorCode::ChannelNotFound,
            ErrorCode::MessageNotFound,
            ErrorCode::ExtensionInstanceNotFound,
            ErrorCode::UnknownSpace => Response::HTTP_NOT_FOUND,
            ErrorCode::NotAMember,
            ErrorCode::ActionNotAllowed,
            ErrorCode::ReactionNotAllowed,
            ErrorCode::Unauthorized => Response::HTTP_FORBIDDEN,
            ErrorCode::Unauthenticated => Response::HTTP_UNAUTHORIZED,
            ErrorCode::StaleRevision => Response::HTTP_PRECONDITION_FAILED,
            ErrorCode::FingerprintMismatch,
            ErrorCode::FingerprintVersion,
            ErrorCode::DuplicateExtension,
            ErrorCode::ReceiptContention,
            ErrorCode::ReceiptIsolation,
            ErrorCode::ReceiptIntent,
            ErrorCode::Frozen => Response::HTTP_CONFLICT,
            ErrorCode::RateLimitExceeded => Response::HTTP_TOO_MANY_REQUESTS,
            ErrorCode::AttachmentTooLarge => Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            ErrorCode::StorageDriverUnavailable => Response::HTTP_SERVICE_UNAVAILABLE,
            ErrorCode::FeatureUnavailable => Response::HTTP_NOT_IMPLEMENTED,
            ErrorCode::InvalidExtensionDefinition,
            ErrorCode::InternalError => Response::HTTP_INTERNAL_SERVER_ERROR,
            default => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }
}
