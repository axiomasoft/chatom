<?php

declare(strict_types=1);

use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\Diagnostics\ForumDoctorCheck;
use Chatom\Forum\Enums\ForumErrorCode;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\ForumPlugin;
use Chatom\Plugins\PluginRegistrar;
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

it('binds closed-schema ForumOptions and rejects unknown keys', function (): void {
    $options = app(ForumOptions::class);

    expect($options)->toBeInstanceOf(OptionsFactory::class);

    expect(static fn (): ForumOptions => ForumOptions::fromArray([
        ...config('chatom-forum'),
        'bogus_flag' => true,
    ], 'chatom-forum'))->toThrow(InvalidConfiguration::class);
});

it('registers ForumErrorCode definitions and coded exception descriptors', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (ForumErrorCode::cases() as $code) {
        $definition = $registry->get($code);

        expect($definition->type)->toBe('urn:packman:problem:'.$code->value())
            ->and($definition->defaultStatus)->toBe($code->httpStatus())
            ->and($code->title())->not->toBe('')
            ->and($code->problemCategory())->not->toBeNull();
    }

    expect(ForumSpaceMisconfiguredException::sharedCompanionTable('forum', 'other', 'chatom_forum_topics')->errorDescriptor()->errorCode)
        ->toBe(ForumErrorCode::SpaceMisconfigured);
});

it('registers ForumPlugin facets and ForumDoctorCheck', function (): void {
    $plugin = new ForumPlugin;
    $profile = ExtensionInspector::inspect($plugin);

    expect($plugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->hasConfiguration)->toBeTrue()
        ->and($profile->slotContributions)->not->toBeEmpty()
        ->and($profile->hasSchema)->toBeTrue()
        ->and($profile->schemaSetProviders)->not->toBeEmpty()
        ->and($profile->panelProviders)->not->toBeEmpty()
        ->and($profile->healthChecks)->not->toBeEmpty()
        ->and($profile->problemProviders)->not->toBeEmpty();

    expect(app(PanelRegistry::class)->get('chatom-forum')->slots())->not->toBeEmpty();

    $sets = array_values(array_filter(
        app(SchemaSets::class)->all(),
        static fn ($set): bool => $set->package === 'axiomasoft/chatom-forum' && $set->name === 'forum',
    ));
    expect($sets)->toHaveCount(1)
        ->and($sets[0]->path)->toEndWith('/database/migrations');

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($described)->toContain('chatom.forum');

    $checks = array_values(array_filter(
        app(DoctorRegistryContract::class)->all(),
        static fn (DoctorCheck $check): bool => $check instanceof ForumDoctorCheck,
    ));
    expect($checks)->toHaveCount(1);

    $staticFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $registrar = new PluginRegistrar('chatom.forum');
    $plugin->contribute($registrar);
    expect($plugin->configRoot())->toBe('chatom-forum')
        ->and($plugin->defaultConfigPath())->toBeFile()
        ->and($plugin->optionsClass())->toBe(ForumOptions::class)
        ->and($plugin->slotContributions())->not->toBeEmpty()
        ->and($plugin->tablePrefix())->toBe('chatom_forum')
        ->and($plugin->tableNouns())->not->toBeEmpty()
        ->and($plugin->schemaSetProviders())->not->toBeEmpty()
        ->and($plugin->schemaComponents())->not->toBeEmpty()
        ->and($plugin->panelProviders())->not->toBeEmpty()
        ->and($plugin->healthChecks())->toBe([ForumDoctorCheck::class])
        ->and($plugin->problemProviders())->not->toBeEmpty();
});
