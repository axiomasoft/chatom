<?php

declare(strict_types=1);

namespace Chatom\Errors\Internal\Services;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Exceptions\ChannelTransitionException;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Documents\Exceptions\DuplicateExtensionException;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Exceptions\ExtensionNotInteractiveException;
use Chatom\Documents\Exceptions\InvalidExtensionDefinitionException;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Exceptions\InvalidPipelineException;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Exceptions\ReceiptIsolationException;
use Chatom\Operations\Exceptions\UnknownFingerprintVersionException;
use Chatom\Pins\Exceptions\PinTransitionException;
use Chatom\Plugins\Legacy\ProvidesErrorCode;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Exceptions\ReactionTransitionException;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Exceptions\StaleScopeException;
use Chatom\Spaces\Exceptions\UnknownPanelConnectionException;
use Chatom\Spaces\Exceptions\UnknownPanelException;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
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
            $exception instanceof ProvidesErrorCode => $exception->errorCode(),
            $exception instanceof ActionNotAllowedException => ErrorCode::ActionNotAllowed,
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
