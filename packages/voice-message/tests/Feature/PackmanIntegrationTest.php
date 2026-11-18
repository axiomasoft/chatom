<?php

declare(strict_types=1);

use Chatom\Plugins\PluginRegistrar;
use Chatom\VoiceMessage\Configuration\VoiceMessageOptions;
use Chatom\VoiceMessage\Diagnostics\VoiceMessageDoctorCheck;
use Chatom\VoiceMessage\Enums\VoiceMessageProblemCode;
use Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Enums\CheckStatus;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Extensions\ExtensionInspector;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginInspector;

it('binds closed-schema VoiceMessageOptions and rejects unknown keys', function (): void {
    $options = app(VoiceMessageOptions::class);

    expect($options)->toBeInstanceOf(OptionsFactory::class);

    expect(static fn (): VoiceMessageOptions => VoiceMessageOptions::fromArray([
        ...config('chatom-voice-message'),
        'unexpected' => true,
    ], 'chatom-voice-message'))->toThrow(InvalidConfiguration::class);
});

it('registers VoiceMessageProblemCode definitions and coded exception descriptors', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (VoiceMessageProblemCode::cases() as $code) {
        $definition = $registry->get($code);

        expect($definition->type)->toBe('urn:packman:problem:'.$code->value())
            ->and($definition->defaultStatus)->toBe($code->httpStatus());
    }

    expect(MediaProbeUnavailableException::binaryMissing()->errorDescriptor()->errorCode)
        ->toBe(VoiceMessageProblemCode::ProbeUnavailable);
});

it('registers VoiceMessagePlugin facets and VoiceMessageDoctorCheck', function (): void {
    $plugin = new VoiceMessagePlugin;
    $profile = ExtensionInspector::inspect($plugin);

    expect($plugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->hasConfiguration)->toBeTrue()
        ->and($profile->providedCapabilities)->not->toBeEmpty()
        ->and($profile->panelProviders)->not->toBeEmpty()
        ->and($profile->healthChecks)->not->toBeEmpty()
        ->and($profile->problemProviders)->not->toBeEmpty();

    expect(app(PanelRegistry::class)->get('chatom-voice-message')->slots())->not->toBeEmpty();

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($described)->toContain('chatom.voice-message');

    $checks = array_values(array_filter(
        app(DoctorRegistryContract::class)->all(),
        static fn (DoctorCheck $check): bool => $check instanceof VoiceMessageDoctorCheck,
    ));
    expect($checks)->toHaveCount(1);

    $staticFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $registrar = new PluginRegistrar('chatom.voice-message');
    $plugin->contribute($registrar);
    expect($plugin->configRoot())->toBe('chatom-voice-message')
        ->and($plugin->defaultConfigPath())->toBeFile()
        ->and($plugin->optionsClass())->toBe(VoiceMessageOptions::class)
        ->and($plugin->providedCapabilities())->not->toBeEmpty()
        ->and($plugin->panelProviders())->not->toBeEmpty()
        ->and($plugin->healthChecks())->toBe([VoiceMessageDoctorCheck::class])
        ->and($plugin->problemProviders())->not->toBeEmpty();
});
