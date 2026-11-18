<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Configuration\AttachmentsOptions;
use Chatom\Attachments\Diagnostics\AttachmentsDoctorCheck;
use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Plugins\PluginRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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
use Packman\Schema\Contracts\Migration\SchemaSets;

uses(RefreshDatabase::class);

it('binds closed-schema AttachmentsOptions and rejects unknown keys', function (): void {
    $options = app(AttachmentsOptions::class);

    expect($options)->toBeInstanceOf(OptionsFactory::class);

    expect(static fn (): AttachmentsOptions => AttachmentsOptions::fromArray([
        ...config('chatom-attachments'),
        'unknown_flag' => true,
    ], 'chatom-attachments'))->toThrow(InvalidConfiguration::class);
});

it('registers AttachmentsErrorCode definitions and coded exception descriptors', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (AttachmentsErrorCode::cases() as $code) {
        $definition = $registry->get($code);

        expect($definition->type)->toBe('urn:packman:problem:'.$code->value())
            ->and($definition->defaultStatus)->toBe($code->httpStatus())
            ->and($code->title())->not->toBe('')
            ->and($code->problemCategory())->not->toBeNull();
    }

    expect(AttachmentsDisabledException::forSpace('default')->errorDescriptor()->errorCode)
        ->toBe(AttachmentsErrorCode::Disabled)
        ->and((new AttachmentTooLargeException(100, 200))->errorDescriptor()->errorCode)
        ->toBe(AttachmentsErrorCode::TooLarge);
});

it('registers AttachmentsPlugin facets, SchemaSets, and AttachmentsDoctorCheck', function (): void {
    $plugin = new AttachmentsPlugin;
    $profile = ExtensionInspector::inspect($plugin);

    expect($plugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->hasConfiguration)->toBeTrue()
        ->and($profile->providedCapabilities)->not->toBeEmpty()
        ->and($profile->slotContributions)->not->toBeEmpty()
        ->and($profile->hasSchema)->toBeTrue()
        ->and($profile->panelProviders)->not->toBeEmpty()
        ->and($profile->healthChecks)->not->toBeEmpty()
        ->and($profile->problemProviders)->not->toBeEmpty();

    expect(app(PanelRegistry::class)->get('chatom-attachments')->slots())->not->toBeEmpty();

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($described)->toContain('chatom.attachments');

    $sets = array_values(array_filter(
        app(SchemaSets::class)->all(),
        static fn ($set): bool => $set->package === 'axiomasoft/chatom-attachments' && $set->name === 'attachments',
    ));
    expect($sets)->toHaveCount(1)
        ->and($sets[0]->path)->toEndWith('/database/migrations');

    Storage::fake('local');
    $checks = array_values(array_filter(
        app(DoctorRegistryContract::class)->all(),
        static fn (DoctorCheck $check): bool => $check instanceof AttachmentsDoctorCheck,
    ));
    expect($checks)->toHaveCount(1);

    $staticFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $registrar = new PluginRegistrar('chatom.attachments');
    $plugin->contribute($registrar);
    expect($plugin->configRoot())->toBe('chatom-attachments')
        ->and($plugin->defaultConfigPath())->toBeFile()
        ->and($plugin->optionsClass())->toBe(AttachmentsOptions::class)
        ->and($plugin->providedCapabilities())->not->toBeEmpty()
        ->and($plugin->slotContributions())->not->toBeEmpty()
        ->and($plugin->tablePrefix())->toBe('chatom')
        ->and($plugin->tableNouns())->toBe(['attachments'])
        ->and($plugin->schemaSetProviders())->not->toBeEmpty()
        ->and($plugin->schemaComponents())->not->toBeEmpty()
        ->and($plugin->panelProviders())->not->toBeEmpty()
        ->and($plugin->healthChecks())->toBe([AttachmentsDoctorCheck::class])
        ->and($plugin->problemProviders())->not->toBeEmpty();
});
