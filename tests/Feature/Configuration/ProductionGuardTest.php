<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Internal\Services\ConfigurationDiagnostics;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

// Leave production before the database teardown resolves definitions with the unsafe overrides still applied.
afterEach(fn () => app()->detectEnvironment(fn (): string => 'testing'));

final class UnsafeSafetySpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('unsafe_space')->tablePrefix('unsafe_')
            ->setting('messages.max_length', 0)->setting('slow_mode', 86401);
    }
}

final class MalformedSafetySpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('malformed_space')->tablePrefix('malformed_')
            ->setting('messages.max_length', '100000')->setting('slow_mode', -1);
    }
}

final class BoundedSafetySpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('bounded_space')->tablePrefix('bounded_')
            ->setting('messages.max_length', 100000)->setting('slow_mode', 0);
    }
}

it('rejects all unsafe limits in production without explicit acceptance', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    ChatomConfig::override([
        'chatom.unsafe.allow_in_production' => false,
        'chatom.messages.unsafe_unbounded' => true,
        'chatom-attachments.unsafe_unbounded' => true,
    ]);

    try {
        app(RuntimeDefinitions::class);
        $this->fail('Production must reject unsafe limits.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toHaveCount(2)
            ->and(implode("\n", $exception->problems()))->toContain(
                'chatom.messages.unsafe_unbounded: unsafe setting is not allowed in production',
                'chatom-attachments.unsafe_unbounded: unsafe setting is not allowed in production',
                'CHATOM_ALLOW_UNSAFE=true',
            );
    }
});

it('allows explicitly accepted production risk and records every unsafe path', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    ChatomConfig::override([
        'chatom.unsafe.allow_in_production' => true,
        'chatom.messages.unsafe_unbounded' => true,
        'chatom-attachments.unsafe_unbounded' => true,
    ]);
    expect(app(RuntimeDefinitions::class)->unsafePaths)->toBe([
        'chatom-attachments.unsafe_unbounded',
        'chatom.messages.unsafe_unbounded',
    ])->and(app(AttachmentSettings::class)->maxSizeFor(null, 'image'))->toBeNull();
});

it('allows local unsafe settings while retaining bounded space overrides', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    ChatomConfig::override([
        'chatom.unsafe.allow_in_production' => false,
        'chatom.messages.unsafe_unbounded' => true,
        'chatom.spaces' => [BoundedSafetySpace::class],
    ]);
    $definitions = app(RuntimeDefinitions::class);
    expect($definitions->unsafePaths)->toBe(['chatom.messages.unsafe_unbounded'])
        ->and($definitions->spaces->get('bounded_space')->settingValue('messages.max_length'))->toBe(100000)
        ->and($definitions->spaces->get('bounded_space')->settingValue('slow_mode'))->toBe(0);
});

it('reports each enabled unsafe limit in the doctor JSON configuration slice', function (): void {
    ChatomConfig::override([
        'chatom.messages.unsafe_unbounded' => true,
        'chatom-attachments.unsafe_unbounded' => true,
    ]);
    $diagnostics = array_values(array_filter(
        ConfigurationDiagnostics::collectArrays(app(RuntimeDefinitions::class)),
        fn (array $row): bool => $row['code'] === 'CFG-UNSAFE-001',
    ));
    expect($diagnostics)->toHaveCount(2)
        ->and(array_column($diagnostics, 'severity'))->toBe(['warning', 'warning']);
    expect(Artisan::call('chatom:doctor', ['--format' => 'json']))->toBe(0);
    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $findings = array_values(array_filter($payload['findings'], fn (array $row): bool => $row['code'] === 'CFG-UNSAFE-001'));
    expect($findings)->toHaveCount(2)
        ->and(array_column($findings, 'slice'))->toBe(['DOC-CONFIG', 'DOC-CONFIG'])
        ->and(implode("\n", array_column($findings, 'message')))->toContain(
            'chatom.messages.unsafe_unbounded', 'chatom-attachments.unsafe_unbounded',
        );
});

it('aggregates invalid overrides across spaces and validates attachment overrides in their owner', function (): void {
    ChatomConfig::override([
        'chatom.messages.unsafe_unbounded' => true,
        'chatom.spaces' => [UnsafeSafetySpace::class, MalformedSafetySpace::class],
    ]);

    try {
        app(RuntimeDefinitions::class);
        $this->fail('Every override must be validated even when global limits are lifted.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toBe([
            'spaces.malformed_space.settings.messages.max_length: must be an integer, got string',
            'spaces.malformed_space.settings.slow_mode: must be between 0 and 86400, got -1',
            'spaces.unsafe_space.settings.messages.max_length: must be between 1 and 100000, got 0',
            'spaces.unsafe_space.settings.slow_mode: must be between 0 and 86400, got 86401',
        ]);
    }

    ChatomConfig::override(['chatom.spaces' => [], 'chatom-attachments.unsafe_unbounded' => true]);
    $settings = app(AttachmentSettings::class);
    expect(fn () => $settings->maxSizeFor(['image' => 0], 'image', 'unsafe_space'))
        ->toThrow(InvalidConfigurationException::class, 'spaces.unsafe_space.settings.attachments.max_size.image: must be between 1 and 10737418240, got 0')
        ->and(fn () => $settings->maxSizeFor(['document' => 10737418241], 'image', 'unsafe_space'))
        ->toThrow(InvalidConfigurationException::class, 'spaces.unsafe_space.settings.attachments.max_size.document: must be between 1 and 10737418240')
        ->and(fn () => $settings->allowedTypesFor(['unknown'], 'unsafe_space'))
        ->toThrow(InvalidConfigurationException::class, 'spaces.unsafe_space.settings.attachments.allowed_types.0: must be one of');
});
