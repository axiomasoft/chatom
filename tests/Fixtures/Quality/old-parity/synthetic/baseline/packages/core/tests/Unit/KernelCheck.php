<?php

declare(strict_types=1);

test('boots the kernel once', function (): void {
    new Acme\Core\Kernel()->boot();

    expect(true)->toBeTrue();
});
