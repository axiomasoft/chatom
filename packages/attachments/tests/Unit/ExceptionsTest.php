<?php

declare(strict_types=1);

use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Spaces\Exceptions\UnknownSpaceException;

it('exposes the machine-readable reason on MessageRejectedException', function (): void {
    $exception = new MessageRejectedException(reason: RejectionCode::BlockedContent);

    expect($exception->reason())->toBe(RejectionCode::BlockedContent)
        ->and($exception->getMessage())->toBe('blocked_content');
});

it('prefers an explicit message over the reason on MessageRejectedException', function (): void {
    $exception = new MessageRejectedException(reason: RejectionCode::BlockedContent, message: 'Pipe rejected the message.');

    expect($exception->reason()->code())->toBe('blocked_content')
        ->and($exception->getMessage())->toBe('Pipe rejected the message.');
});

it('exposes the cooldown on RateLimitExceededException', function (): void {
    $exception = new RateLimitExceededException(retryAfter: 30);

    expect($exception->retryAfter())->toBe(30)
        ->and($exception->getMessage())->toBe('Rate limit exceeded, retry after 30s.');
});

it('prefers an explicit message over the default on RateLimitExceededException', function (): void {
    $exception = new RateLimitExceededException(retryAfter: 30, message: 'Slow down.');

    expect($exception->retryAfter())->toBe(30)
        ->and($exception->getMessage())->toBe('Slow down.');
});

it('exposes both sizes on AttachmentTooLargeException', function (): void {
    $exception = new AttachmentTooLargeException(maxBytes: 1024, actualBytes: 4096);

    expect($exception->maxBytes())->toBe(1024)
        ->and($exception->actualBytes())->toBe(4096)
        ->and($exception->getMessage())->toBe('Attachment of 4096 bytes exceeds the limit of 1024 bytes.');
});

it('prefers an explicit message over the default on AttachmentTooLargeException', function (): void {
    $exception = new AttachmentTooLargeException(maxBytes: 1024, actualBytes: 4096, message: 'Too big.');

    expect($exception->maxBytes())->toBe(1024)
        ->and($exception->actualBytes())->toBe(4096)
        ->and($exception->getMessage())->toBe('Too big.');
});

it('is a ChatomException for every domain exception', function (string $class): void {
    $exception = $class::forMessage('boom');

    expect($exception)->toBeInstanceOf(ChatomException::class);
})->with([
    ChannelNotFoundException::class,
    InvalidChannelTypeException::class,
    NotAMemberException::class,
    UnknownSpaceException::class,
]);

it('makes the carrier exceptions ChatomException instances too', function (): void {
    expect(new MessageRejectedException(reason: RejectionCode::Muted))->toBeInstanceOf(ChatomException::class)
        ->and(new RateLimitExceededException(retryAfter: 1))->toBeInstanceOf(ChatomException::class)
        ->and(new AttachmentTooLargeException(maxBytes: 1, actualBytes: 2))->toBeInstanceOf(ChatomException::class);
});

it('roots ChatomException at RuntimeException', function (): void {
    $exception = ChannelNotFoundException::forMessage('nope');

    expect($exception)->toBeInstanceOf(RuntimeException::class)
        ->and($exception)->toBeInstanceOf(Throwable::class);
});

it('keeps a stable error code independent of the exception class basename', function (): void {
    $exception = MessageNotFoundException::forMessage('gone');

    expect($exception->errorCode())->toBe(ErrorCode::MessageNotFound->value)
        ->and($exception->errorCode())->toBe('message_not_found')
        ->and($exception->errorCode())->not->toBe('message_not_found_exception')
        ->and(class_basename($exception))->toBe('MessageNotFoundException');
});

it('maps transition and receipt rejections to product codes, not class names', function (): void {
    $stale = MessageTransitionException::fromOutcome(
        outcome: MessageTransitionCode::StaleRevision->value,
        message: 'stale',
    );
    $conflict = ReceiptConflictException::fromCode(ReceiptCode::FingerprintMismatch);

    expect($stale->errorCode())->toBe(ErrorCode::StaleRevision->value)
        ->and($stale->errorCode())->toBe('stale_revision')
        ->and($conflict->errorCode())->toBe(ErrorCode::FingerprintMismatch->value)
        ->and($conflict->errorCode())->toBe('fingerprint_mismatch');
});
