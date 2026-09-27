<?php

declare(strict_types=1);

use Chatom\Voice\VoiceServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(VoiceServiceProvider::class))->not->toBeEmpty();
});

it('merges the package configuration', function (): void {
    expect(config('chatom-voice'))->toBeArray();
});
