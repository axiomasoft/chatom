<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums;

/**
 * Stable machine identity for a domain failure (D13/D22, CH-103).
 *
 * Codes are product literals, not `class_basename`. HTTP status mapping is
 * owned by P07.3; this enum does not carry a status number.
 */
enum ErrorCode: string
{
    case ActionNotAllowed = 'action_not_allowed';
    case AttachmentTooLarge = 'attachment_too_large';
    case AttachmentsDisabled = 'attachments_disabled';
    case CapabilityAbsent = 'capability_absent';
    case ChannelNotFound = 'channel_not_found';
    case DirectChannelsUnsupported = 'direct_channels_unsupported';
    case DuplicateExtension = 'duplicate_extension';
    case ExtensionInstanceNotFound = 'extension_instance_not_found';
    case ExtensionNotInteractive = 'extension_not_interactive';
    case FingerprintMismatch = 'fingerprint_mismatch';
    case FingerprintVersion = 'fingerprint_version';
    case Frozen = 'frozen';
    case FrozenDefinition = 'frozen_definition';
    case FeatureUnavailable = 'feature_unavailable';
    case InternalError = 'internal_error';
    case InvalidChannelType = 'invalid_channel_type';
    case InvalidConfiguration = 'invalid_configuration';
    case InvalidExtensionDefinition = 'invalid_extension_definition';
    case InvalidIntent = 'invalid_intent';
    case InvalidPipeline = 'invalid_pipeline';
    case MessageNotFound = 'message_not_found';
    case MessageRejected = 'message_rejected';
    case MixedConnection = 'mixed_connection';
    case NotAMember = 'not_a_member';
    case RateLimitExceeded = 'rate_limit_exceeded';
    case RepairRefused = 'repair_refused';
    case ReactionNotAllowed = 'reaction_not_allowed';
    case ReceiptContention = 'receipt_contention';
    case ReceiptIsolation = 'receipt_isolation';
    case ReceiptIntent = 'receipt_intent';
    case SharedStorage = 'shared_storage';
    case StaleRevision = 'stale_revision';
    case StaleScope = 'stale_scope';
    case StorageDriverUnavailable = 'storage_driver_unavailable';
    case Unauthorized = 'unauthorized';
    case Unauthenticated = 'unauthenticated';
    case UnknownExtension = 'unknown_extension';
    case UnknownSpace = 'unknown_space';
    case UnknownSpaceConnection = 'unknown_space_connection';
    case ValidationFailed = 'validation_failed';
}
