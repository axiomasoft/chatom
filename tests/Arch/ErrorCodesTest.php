<?php

declare(strict_types=1);

use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Tests\Arch\Support\ApiSurface;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

it('keeps error codes unique and owned by their package', function (): void {
    $surface = ApiSurface::fromRoot(dirname(__DIR__, 2));
    $seen = [];
    foreach ($surface->types() as $fqcn => $owner) {
        if (! enum_exists($fqcn) || ! str_ends_with($fqcn, 'ErrorCode')) {
            continue;
        }
        $slug = str_replace('-', '_', $owner['package']);
        foreach ($fqcn::cases() as $case) {
            if ($fqcn === ChatomErrorCode::class) {
                expect($case->value)->toMatch('/^chatom\.[a-z][a-z0-9_]*$/')
                    ->and($case->category())->toBeInstanceOf(PackmanErrorCategory::class);

                continue;
            }
            $pattern = $owner['package'] === 'core' ? '/^[a-z][a-z0-9_]*$/' : '/^'.preg_quote($slug, '/').'\.[a-z][a-z0-9_]*$/';
            expect($case->value)->toMatch($pattern)->and($seen)->not->toHaveKey($case->value)
                ->and($case->category())->toBeInstanceOf(ErrorCategory::class);
            $seen[$case->value] = $fqcn;
        }
    }
    expect(count($seen))->toBeGreaterThan(40);
});

it('rejects unsafe diagnostic contexts and malformed codes', function (string $code, array $context): void {
    expect(fn () => new class($code, ErrorCategory::Invalid, 'Rejected.', $context) extends ChatomException {})
        ->toThrow(InvalidArgumentException::class);
})->with([
    'malformed code' => ['Bad-Code', []],
    'secret' => ['invalid_command', ['api_key' => 'private']],
    'payload' => ['invalid_command', ['payload' => ['message' => 'private']]],
]);

it('carries stable identity and safe context with the original cause', function (): void {
    $previous = new RuntimeException('Original cause.');
    $exception = new class('channel_not_found', ErrorCategory::NotFound, 'Missing channel.', ['channel' => '123'], $previous) extends ChatomException {};
    expect($exception->errorCode())->toBe('channel_not_found')
        ->and($exception->category())->toBe(ErrorCategory::NotFound)
        ->and($exception->is(ErrorCode::ChannelNotFound))->toBeTrue()
        ->and($exception->is(ErrorCode::MessageNotFound))->toBeFalse()
        ->and($exception->context())->toBe(['channel' => '123'])
        ->and($exception->getPrevious())->toBe($previous);
});

it('rejects successful transition outcomes as exception identities', function (): void {
    expect(fn () => MessageTransitionException::fromOutcome('created', 'Successful.'))
        ->toThrow(LogicException::class)
        ->and(fn () => ReceiptConflictException::fromCode(ReceiptCode::Created))
        ->toThrow(LogicException::class);
});
