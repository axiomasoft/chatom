<?php

declare(strict_types=1);

use Chatom\Plugins\PluginRegistrar;
use Chatom\Webhooks\Configuration\WebhooksOptions;
use Chatom\Webhooks\Diagnostics\WebhooksDoctorCheck;
use Chatom\Webhooks\Enums\WebhooksErrorCode;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('binds closed-schema WebhooksOptions and rejects unknown keys', function (): void {
    $options = app(WebhooksOptions::class);

    expect($options)->toBeInstanceOf(OptionsFactory::class);

    expect(static fn (): WebhooksOptions => WebhooksOptions::fromArray([
        ...config('chatom-webhooks'),
        'bogus_key' => true,
    ], 'chatom-webhooks'))->toThrow(InvalidConfiguration::class);
});

it('registers WebhooksErrorCode definitions and coded exception descriptors', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (WebhooksErrorCode::cases() as $code) {
        $definition = $registry->get($code);

        expect($definition->type)->toBe('urn:packman:problem:'.$code->value())
            ->and($definition->defaultStatus)->toBe($code->httpStatus());
    }

    expect((new UnknownWebhookEndpointException('ep-1'))->errorDescriptor()->errorCode)
        ->toBe(WebhooksErrorCode::UnknownEndpoint);
});

it('registers WebhooksPlugin facets, SchemaSets, and WebhooksDoctorCheck', function (): void {
    $plugin = new WebhooksPlugin;
    $profile = ExtensionInspector::inspect($plugin);

    expect($plugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->hasConfiguration)->toBeTrue()
        ->and($profile->slotContributions)->not->toBeEmpty()
        ->and($profile->hasSchema)->toBeTrue()
        ->and($profile->panelProviders)->not->toBeEmpty()
        ->and($profile->healthChecks)->not->toBeEmpty()
        ->and($profile->problemProviders)->not->toBeEmpty();

    expect(app(PanelRegistry::class)->get('chatom-webhooks')->slots())->not->toBeEmpty();

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($described)->toContain('chatom.webhooks');

    $sets = array_values(array_filter(
        app(SchemaSets::class)->all(),
        static fn ($set): bool => $set->package === 'axiomasoft/chatom-webhooks' && $set->name === 'webhooks',
    ));
    expect($sets)->toHaveCount(1)
        ->and($sets[0]->path)->toEndWith('/database/migrations');

    $checks = array_values(array_filter(
        app(DoctorRegistryContract::class)->all(),
        static fn (DoctorCheck $check): bool => $check instanceof WebhooksDoctorCheck,
    ));
    expect($checks)->toHaveCount(1);

    $staticFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $registrar = new PluginRegistrar('chatom.webhooks');
    $plugin->contribute($registrar);
    expect($plugin->configRoot())->toBe('chatom-webhooks')
        ->and($plugin->defaultConfigPath())->toBeFile()
        ->and($plugin->optionsClass())->toBe(WebhooksOptions::class)
        ->and($plugin->slotContributions())->not->toBeEmpty()
        ->and($plugin->tablePrefix())->toBe('chatom')
        ->and($plugin->tableNouns())->toBe(['webhook_endpoints', 'webhook_deliveries'])
        ->and($plugin->schemaSetProviders())->not->toBeEmpty()
        ->and($plugin->schemaComponents())->not->toBeEmpty()
        ->and($plugin->panelProviders())->not->toBeEmpty()
        ->and($plugin->healthChecks())->toBe([WebhooksDoctorCheck::class])
        ->and($plugin->problemProviders())->not->toBeEmpty();
});
