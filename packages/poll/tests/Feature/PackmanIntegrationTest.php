<?php

declare(strict_types=1);

use Chatom\Plugins\PluginRegistrar;
use Chatom\Poll\Diagnostics\PollDoctorCheck;
use Chatom\Poll\Enums\PollErrorCode;
use Chatom\Poll\Exceptions\InvalidPollException;
use Chatom\Poll\PollPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('registers PollErrorCode definitions and coded exception descriptors', function (): void {
    $registry = app(ProblemRegistry::class);

    foreach (PollErrorCode::cases() as $code) {
        $definition = $registry->get($code);

        expect($definition->type)->toBe('urn:packman:problem:'.$code->value())
            ->and($definition->defaultStatus)->toBe($code->httpStatus());
    }

    expect(InvalidPollException::invalidVote('Bad option.', 'opt-1')->errorDescriptor()->errorCode)
        ->toBe(PollErrorCode::InvalidVote)
        ->and(InvalidPollException::invalidState('Poll closed.')->errorDescriptor()->errorCode)
        ->toBe(PollErrorCode::InvalidState);
});

it('registers PollPlugin facets, SchemaSets, and PollDoctorCheck', function (): void {
    $plugin = new PollPlugin;
    $profile = ExtensionInspector::inspect($plugin);

    expect($plugin)->toBeInstanceOf(ExtensionPlugin::class)
        ->and($profile->hasSchema)->toBeTrue()
        ->and($profile->panelProviders)->not->toBeEmpty()
        ->and($profile->healthChecks)->not->toBeEmpty()
        ->and($profile->problemProviders)->not->toBeEmpty();

    expect(app(PanelRegistry::class)->get('chatom-poll')->slots())->not->toBeEmpty();

    $described = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($described)->toContain('chatom.poll');

    $sets = array_values(array_filter(
        app(SchemaSets::class)->all(),
        static fn ($set): bool => $set->package === 'axiomasoft/chatom-poll' && $set->name === 'poll',
    ));
    expect($sets)->toHaveCount(1)
        ->and($sets[0]->path)->toEndWith('/database/migrations');

    $checks = array_values(array_filter(
        app(DoctorRegistryContract::class)->all(),
        static fn (DoctorCheck $check): bool => $check instanceof PollDoctorCheck,
    ));
    expect($checks)->toHaveCount(1);

    $staticFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: false, sampleLimit: 10));
    expect($staticFindings)->not->toBeEmpty()
        ->and($staticFindings[0]->status)->toBe(CheckStatus::Ok);

    $probedFindings = $checks[0]->run(new DoctorContext(production: false, probeStorage: true, sampleLimit: 10));
    expect($probedFindings)->not->toBeEmpty()
        ->and($probedFindings[0]->status)->toBe(CheckStatus::Ok);

    $registrar = new PluginRegistrar('chatom.poll');
    $plugin->contribute($registrar);
    expect($plugin->tablePrefix())->toBe('chatom')
        ->and($plugin->tableNouns())->toBe(['polls', 'poll_votes'])
        ->and($plugin->schemaSetProviders())->not->toBeEmpty()
        ->and($plugin->schemaComponents())->not->toBeEmpty()
        ->and($plugin->panelProviders())->not->toBeEmpty()
        ->and($plugin->healthChecks())->toBe([PollDoctorCheck::class])
        ->and($plugin->problemProviders())->not->toBeEmpty();
});
