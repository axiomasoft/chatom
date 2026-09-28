<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Persistence\EloquentChannelRepository;
use Chatom\Messages\Internal\Persistence\EloquentMessageRepository;
use Chatom\Pins\Internal\Persistence\EloquentPinRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('records QRY-JSON-FILTER absence: query owners do not contain JSON on extra_data', function (): void {
    $files = [
        (new ReflectionClass(EloquentChannelRepository::class))->getFileName(),
        (new ReflectionClass(EloquentMessageRepository::class))->getFileName(),
        (new ReflectionClass(EloquentPinRepository::class))->getFileName(),
    ];

    foreach ($files as $file) {
        expect($file)->toBeString();
        $source = (string) file_get_contents($file);
        expect($source)->not->toContain('whereJsonContains')
            ->and($source)->not->toContain('whereJsonLength')
            ->and($source)->not->toContain('@>');
    }
});
