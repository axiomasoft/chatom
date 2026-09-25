<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Enums\Errors\ErrorCode;
use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Attachments\AttachmentsDisabledException;
use Chatom\Exceptions\Attachments\AttachmentTooLargeException;
use Chatom\Exceptions\Capabilities\CapabilityAbsentException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\Channels\ChannelTransitionException;
use Chatom\Exceptions\Channels\DirectChannelsUnsupportedException;
use Chatom\Exceptions\ChannelTypes\InvalidChannelTypeException;
use Chatom\Exceptions\ChatomException;
use Chatom\Exceptions\Configuration\FrozenDefinitionException;
use Chatom\Exceptions\Configuration\InvalidConfigurationException;
use Chatom\Exceptions\Configuration\SharedStorageException;
use Chatom\Exceptions\Configuration\StaleScopeException;
use Chatom\Exceptions\Configuration\UnknownPanelConnectionException;
use Chatom\Exceptions\Drivers\StorageDriverUnavailableException;
use Chatom\Exceptions\Extensions\DuplicateExtensionException;
use Chatom\Exceptions\Extensions\ExtensionInstanceNotFoundException;
use Chatom\Exceptions\Extensions\ExtensionNotInteractiveException;
use Chatom\Exceptions\Extensions\InvalidExtensionDefinitionException;
use Chatom\Exceptions\Extensions\UnknownExtensionException;
use Chatom\Exceptions\Members\MembershipTransitionException;
use Chatom\Exceptions\Messages\MessageNotFoundException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\Messages\MessageTransitionException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Exceptions\Operations\ReceiptConflictException;
use Chatom\Exceptions\Operations\ReceiptContentionException;
use Chatom\Exceptions\Operations\ReceiptIntentException;
use Chatom\Exceptions\Operations\ReceiptIsolationException;
use Chatom\Exceptions\Operations\UnknownFingerprintVersionException;
use Chatom\Exceptions\Panels\UnknownPanelException;
use Chatom\Exceptions\Pins\PinTransitionException;
use Chatom\Exceptions\Pipeline\InvalidPipelineException;
use Chatom\Exceptions\RateLimitExceededException;
use Chatom\Exceptions\Reactions\ReactionNotAllowedException;
use Chatom\Exceptions\Reactions\ReactionTransitionException;
use Chatom\Exceptions\RepairRefusedException;
use Chatom\Exceptions\Storage\MixedConnectionException;
use InvalidArgumentException;

/**
 * Explicit exception → product-code map. Identity survives a class rename
 * (CH-103). The class_basename renderer is the compatibility adapter; P07.3
 * is the removal trigger once HTTP reads this registry.
 */
final class ErrorRegistry
{
    public static function code(ChatomException $exception): ErrorCode
    {
        if ($exception instanceof MessageTransitionException
            || $exception instanceof ChannelTransitionException
            || $exception instanceof MembershipTransitionException
            || $exception instanceof ReactionTransitionException
            || $exception instanceof PinTransitionException) {
            return self::fromOutcome($exception->outcome->value);
        }

        if ($exception instanceof ReceiptConflictException) {
            return match ($exception->receiptCode) {
                ReceiptCode::FingerprintMismatch => ErrorCode::FingerprintMismatch,
                ReceiptCode::FingerprintVersion => ErrorCode::FingerprintVersion,
                default => throw new InvalidArgumentException(
                    "Receipt conflict [{$exception->receiptCode->value}] is not a public error identity.",
                ),
            };
        }

        return match (true) {
            $exception instanceof ActionNotAllowedException => ErrorCode::ActionNotAllowed,
            $exception instanceof AttachmentTooLargeException => ErrorCode::AttachmentTooLarge,
            $exception instanceof AttachmentsDisabledException => ErrorCode::AttachmentsDisabled,
            $exception instanceof CapabilityAbsentException => ErrorCode::CapabilityAbsent,
            $exception instanceof ChannelNotFoundException => ErrorCode::ChannelNotFound,
            $exception instanceof DirectChannelsUnsupportedException => ErrorCode::DirectChannelsUnsupported,
            $exception instanceof DuplicateExtensionException => ErrorCode::DuplicateExtension,
            $exception instanceof ExtensionInstanceNotFoundException => ErrorCode::ExtensionInstanceNotFound,
            $exception instanceof ExtensionNotInteractiveException => ErrorCode::ExtensionNotInteractive,
            $exception instanceof FrozenDefinitionException => ErrorCode::FrozenDefinition,
            $exception instanceof InvalidChannelTypeException => ErrorCode::InvalidChannelType,
            $exception instanceof InvalidConfigurationException => ErrorCode::InvalidConfiguration,
            $exception instanceof InvalidExtensionDefinitionException => ErrorCode::InvalidExtensionDefinition,
            $exception instanceof InvalidPipelineException => ErrorCode::InvalidPipeline,
            $exception instanceof MessageNotFoundException => ErrorCode::MessageNotFound,
            $exception instanceof MessageRejectedException => ErrorCode::MessageRejected,
            $exception instanceof MixedConnectionException => ErrorCode::MixedConnection,
            $exception instanceof NotAMemberException => ErrorCode::NotAMember,
            $exception instanceof RateLimitExceededException => ErrorCode::RateLimitExceeded,
            $exception instanceof RepairRefusedException => ErrorCode::RepairRefused,
            $exception instanceof ReactionNotAllowedException => ErrorCode::ReactionNotAllowed,
            $exception instanceof ReceiptContentionException => ErrorCode::ReceiptContention,
            $exception instanceof ReceiptIntentException => ErrorCode::ReceiptIntent,
            $exception instanceof ReceiptIsolationException => ErrorCode::ReceiptIsolation,
            $exception instanceof SharedStorageException => ErrorCode::SharedStorage,
            $exception instanceof StaleScopeException => ErrorCode::StaleScope,
            $exception instanceof StorageDriverUnavailableException => ErrorCode::StorageDriverUnavailable,
            $exception instanceof UnknownExtensionException => ErrorCode::UnknownExtension,
            $exception instanceof UnknownFingerprintVersionException => ErrorCode::FingerprintVersion,
            $exception instanceof UnknownPanelConnectionException => ErrorCode::UnknownPanelConnection,
            $exception instanceof UnknownPanelException => ErrorCode::UnknownPanel,
            default => throw new InvalidArgumentException(
                'Unregistered chatom exception ['.$exception::class.']. Add an ErrorCode row before throwing it.',
            ),
        };
    }

    private static function fromOutcome(string $outcome): ErrorCode
    {
        return ErrorCode::tryFrom($outcome) ?? throw new InvalidArgumentException(
            "Transition outcome [{$outcome}] is not a public error identity.",
        );
    }
}
