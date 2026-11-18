<?php

declare(strict_types=1);

use Chatom\Audit\AuditIntents;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Configuration\ChatomOptions;
use Chatom\Diagnostics\ChatomDoctorCheck;
use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Search\SearchProjectionSource;
use Chatom\Search\SearchProjectionWriter;
use Chatom\Testkit\Contracts\PluginContractTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Enums\CheckStatus;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Extensions\ExtensionInspector;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\Contracts\Migration\SchemaSets;

uses(RefreshDatabase::class);

it('binds closed-schema ChatomOptions and rejects unknown root keys', function (): void {
    $options = app(ChatomOptions::class);

    expect($options)->toBeInstanceOf(OptionsFactory::class)
        ->and($options->defaultSpace)->toBeNull();

    expect(static fn (): ChatomOptions => ChatomOptions::fromArray([
        ...config('chatom'),
        'typo_section' => ['enabled' => true],
    ], 'chatom'))->toThrow(InvalidConfiguration::class);

    expect(static fn () => ConfigSectionRegistration::assertKnownKeys(app(), [
        'chatom' => [...config('chatom'), 'unexpected_flag' => true],
    ]))->toThrow(InvalidConfiguration::class);
});

it('registers all core ChatomErrorCode problem definitions with Packman ProblemRegistry', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (ErrorCode::cases() as $wire) {
        $packmanCode = ChatomErrorCode::fromChatom($wire);
        $definition = $registry->get($packmanCode);

        expect($packmanCode->value())->toBe('chatom.'.$wire->value)
            ->and($definition->type)->toBe('urn:packman:problem:'.$packmanCode->value());
    }

    $coreException = new class(ErrorCode::ChannelNotFound->value, ErrorCategory::NotFound, 'Channel missing.') extends ChatomException {};
    $coreDescriptor = $coreException->errorDescriptor();

    expect($coreDescriptor->code)->toBe(ChatomErrorCode::ChannelNotFound->value())
        ->and($coreDescriptor->errorCode)->toBe(ChatomErrorCode::ChannelNotFound);

    $companionException = new class('attachments.too_large', ErrorCategory::TooLarge, 'Too big.') extends ChatomException {};
    $companionDescriptor = $companionException->errorDescriptor();

    expect($companionDescriptor->code)->toBe('attachments.too_large')
        ->and($companionDescriptor->errorCode->value())->toBe('attachments.too_large');
});

it('registers ChatomCorePlugin and core adapters as strict code ExtensionPlugins without DB registration', function (): void {
    $corePlugin = new ChatomCorePlugin;
    $profile = ExtensionInspector::inspect($corePlugin);

    expect($corePlugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->persistsInDatabase)->toBeFalse()
        ->and($profile->hasConfiguration)->toBeTrue()
        ->and($profile->optionsClass)->toBe(ChatomOptions::class)
        ->and($profile->hasSchema)->toBeTrue()
        ->and($profile->problemProviders)->not->toBeEmpty();

    foreach ([ChatomCorePlugin::class, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class] as $pluginClass) {
        expect(is_a($pluginClass, ExtensionPlugin::class, true))->toBeTrue()
            ->and(ExtensionInspector::inspect(new $pluginClass)->persistsInDatabase)->toBeFalse();
    }

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );

    expect($described)->toContain('chatom.core', 'chatom.broadcasting', 'chatom.presence', 'chatom.search');
});

it('registers ChatomSchemaSets with Packman SchemaSets', function (): void {
    $sets = app(SchemaSets::class)->all();
    $chatomSets = array_values(array_filter(
        $sets,
        static fn ($set): bool => $set->package === 'axiomasoft/chatom' && $set->name === 'core',
    ));

    expect($chatomSets)->toHaveCount(1)
        ->and($chatomSets[0]->path)->toEndWith('/database/migrations');
});

it('registers ChatomDoctorCheck cleanly for static and storage-probing diagnostics', function (): void {
    $checks = app(DoctorRegistryContract::class)->all();
    $chatomChecks = array_values(array_filter(
        $checks,
        static fn (DoctorCheck $check): bool => $check instanceof ChatomDoctorCheck,
    ));

    expect($chatomChecks)->toHaveCount(1)
        ->and($chatomChecks[0]->key())->toBe('chatom');

    $staticFindings = $chatomChecks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $probedFindings = $chatomChecks[0]->run(new DoctorContext(production: false, probeStorage: true, sampleLimit: 10));
    expect($probedFindings)->not->toBeEmpty()
        ->and($probedFindings[0]->status)->toBe(CheckStatus::Ok);
});

it('keeps public SPI constructors hidden when dependencies are internal', function (): void {
    foreach ([DeliveryWriter::class, SearchProjectionWriter::class, SearchProjectionSource::class, AuditIntents::class] as $class) {
        $constructor = new ReflectionClass($class)->getConstructor();
        expect($constructor?->isPublic())->toBeFalse()
            ->and(app($class))->toBeInstanceOf($class);
    }

    expect(is_a(PluginContractTestCase::class, ChatomExtension::class, true))->toBeFalse()
        ->and((new class('probe') extends PluginContractTestCase
        {
            protected function chatomProviders(): array
            {
                return [];
            }

            protected function plugin(): string
            {
                return ChatomCorePlugin::class;
            }

            /** @return list<class-string<ExtensionPlugin>> */
            public function dependencies(): array
            {
                return $this->dependencyPluginClasses();
            }
        })->dependencies())->toBe([ChatomCorePlugin::class]);
});
