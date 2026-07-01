<?php

declare(strict_types=1);

use Chatom\Exceptions\Attachments\AttachmentTooLargeException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\ChannelTypes\InvalidChannelTypeException;
use Chatom\Exceptions\ChatomException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Exceptions\Panels\UnknownPanelException;
use Chatom\Exceptions\RateLimitExceededException;

it('exposes the machine-readable reason on MessageRejectedException', function (): void {
    $exception = new MessageRejectedException(reason: 'blocked_by_pipe');

    expect($exception->reason())->toBe('blocked_by_pipe')
        ->and($exception->getMessage())->toBe('blocked_by_pipe');
});

it('prefers an explicit message over the reason on MessageRejectedException', function (): void {
    $exception = new MessageRejectedException(reason: 'blocked_by_pipe', message: 'Pipe rejected the message.');

    expect($exception->reason())->toBe('blocked_by_pipe')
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
    $exception = new $class('boom');

    expect($exception)->toBeInstanceOf(ChatomException::class);
})->with([
    ChannelNotFoundException::class,
    InvalidChannelTypeException::class,
    NotAMemberException::class,
    UnknownPanelException::class,
]);

it('makes the carrier exceptions ChatomException instances too', function (): void {
    expect(new MessageRejectedException(reason: 'x'))->toBeInstanceOf(ChatomException::class)
        ->and(new RateLimitExceededException(retryAfter: 1))->toBeInstanceOf(ChatomException::class)
        ->and(new AttachmentTooLargeException(maxBytes: 1, actualBytes: 2))->toBeInstanceOf(ChatomException::class);
});

it('roots ChatomException at RuntimeException', function (): void {
    $exception = new ChannelNotFoundException('nope');

    expect($exception)->toBeInstanceOf(RuntimeException::class)
        ->and($exception)->toBeInstanceOf(Throwable::class);
});
