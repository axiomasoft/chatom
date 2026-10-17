<?php

declare(strict_types=1);

use Chatom\Webhooks\Data\Secret;

it('redacts printing, JSON, exports and exception arguments', function (): void {
    $canary = 'whsec_'.base64_encode(random_bytes(32));
    $secret = Secret::fromString($canary, 4);
    expect($secret->reveal())->toBe($canary)->and($secret->version())->toBe(4)
        ->and((string) $secret)->toBe('[redacted]')
        ->and(json_encode($secret))->toBe('"[redacted]"')
        ->and(print_r($secret, true))->not->toContain($canary)
        ->and(var_export($secret, true))->not->toContain($canary)
        ->and($secret->equals(Secret::fromString($canary, 5)))->toBeTrue()
        ->and($secret->equals(Secret::fromString('whsec_2SmKENGwc1g33EvYXaxkGw887yekfl1TpU8vP1svz/o=', 4)))->toBeFalse();
    expect(fn () => serialize($secret))->toThrow(LogicException::class)
        ->and(fn () => Secret::__set_state([]))->toThrow(LogicException::class)
        ->and(fn () => $secret->__unserialize([]))->toThrow(LogicException::class)
        ->and(fn () => Secret::fromString('', 1))->toThrow(InvalidArgumentException::class, 'secret_format');
});

it('rejects malformed, short and oversized webhook secrets', function (string $value): void {
    expect(fn () => Secret::fromString($value, 1))->toThrow(InvalidArgumentException::class, 'secret_format');
})->with(['plain', 'whsec_', 'whsec_@@@', 'whsec_'.base64_encode(str_repeat('x', 23)), 'whsec_'.base64_encode(str_repeat('x', 65)), 'whsec_'.base64_encode(str_repeat('x', 32))."\n"]);

it('accepts both boundary lengths', function (int $length): void {
    $value = 'whsec_'.base64_encode(str_repeat('x', $length));
    expect(Secret::fromString($value, 1)->reveal())->toBe($value);
})->with([24, 64]);
