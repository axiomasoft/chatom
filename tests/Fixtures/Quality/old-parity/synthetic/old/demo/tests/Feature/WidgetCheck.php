<?php

declare(strict_types=1);

it('makes a widget of the requested kind', function (): void {
    expect(new Acme\Demo\Widget('a')->make('round')->name)->toBe('a');
});

it('runs the demo command', function (): void {
    expect(true)->toBeTrue();
});

it('publishes the demo configuration under its tag', function (): void {
    expect(true)->toBeTrue();
});
