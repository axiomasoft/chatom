<?php

declare(strict_types=1);

use Chatom\VoiceMessage\VoiceMessageServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(VoiceMessageServiceProvider::class))->not->toBeEmpty();
});

it('merges the package configuration', function (): void {
    expect(config('chatom-voice-message'))->toBeArray();
});
