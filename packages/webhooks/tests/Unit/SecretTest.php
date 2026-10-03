<?php

declare(strict_types=1);

use Chatom\Webhooks\Data\Secret;

it('redacts printing, JSON, exports and exception arguments', function (): void {
    $canary = 'chatom-canary-'.bin2hex(random_bytes(16));
    $secret = Secret::fromString($canary, 4);
    expect($secret->reveal())->toBe($canary)->and($secret->version())->toBe(4)
        ->and((string) $secret)->toBe('[redacted]')
        ->and(json_encode($secret))->toBe('"[redacted]"')
        ->and(print_r($secret, true))->not->toContain($canary)
        ->and(var_export($secret, true))->not->toContain($canary)
        ->and($secret->equals(Secret::fromString($canary, 5)))->toBeTrue()
        ->and($secret->equals(Secret::fromString('other', 4)))->toBeFalse();
    expect(fn () => serialize($secret))->toThrow(LogicException::class)
        ->and(fn () => Secret::__set_state([]))->toThrow(LogicException::class)
        ->and(fn () => $secret->__unserialize([]))->toThrow(LogicException::class)
        ->and(fn () => Secret::fromString('', 1))->toThrow(InvalidArgumentException::class, 'secret_required');
});
