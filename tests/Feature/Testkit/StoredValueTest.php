<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Support\StoredValue as AttachmentValue;
use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\Internal\Support\StoredValue as FixtureValue;
use Chatom\Webhooks\Internal\Support\StoredValue as WebhookValue;

pest()->group('database-free');

it('preserves scalar storage identifiers including null false and zero', function (): void {
    foreach ([AttachmentValue::class, FixtureValue::class, WebhookValue::class] as $values) {
        expect($values::string(null))->toBe('')
            ->and($values::string(false))->toBe('')
            ->and($values::string(0))->toBe('0')
            ->and($values::string('0'))->toBe('0')
            ->and($values::string('token'))->toBe('token')
            ->and($values::string(new class implements Stringable
            {
                public function __toString(): string
                {
                    return 'stringable-token';
                }
            }))->toBe('stringable-token');
    }
});

it('refuses compound storage values without leaking their content', function (): void {
    foreach ([AttachmentValue::class, FixtureValue::class, WebhookValue::class] as $values) {
        $canary = 'secret-storage-canary';

        try {
            $values::string(['secret' => $canary]);
            test()->fail('Compound storage values must be refused.');
        } catch (UnexpectedValueException $exception) {
            expect($exception->getMessage())->not->toContain($canary);
        }
        expect(fn () => $values::string(new stdClass))->toThrow(UnexpectedValueException::class);
    }
});

it('keeps scalar integer coercion and refuses compound counters', function (): void {
    foreach ([FixtureValue::class, WebhookValue::class] as $values) {
        expect($values::integer(null))->toBe(0)
            ->and($values::integer(false))->toBe(0)
            ->and($values::integer('42'))->toBe(42)
            ->and(fn () => $values::integer([]))->toThrow(UnexpectedValueException::class);
    }
});

it('refuses a compound database identity before connecting', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    $config['driver'] = ['secret-driver-canary'];
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity($config))->toThrow(UnsafeTestDatabaseException::class);
});
