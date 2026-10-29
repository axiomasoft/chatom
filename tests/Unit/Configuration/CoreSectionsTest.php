<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Sections\ActorsSection;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Illuminate\Foundation\Auth\User;

it('compiles the core sections with bounded message defaults', function (): void {
    $sections = array_map(static fn (string $class): object => new $class, ChatomServiceProvider::CONFIG_SECTIONS);
    expect(array_map(class_basename(...), ChatomServiceProvider::CONFIG_SECTIONS))->toBe([
        'UnsafeSection',
        'RouteSection',
        'ActorsSection',
        'StorageSection',
        'IdsSection',
        'DriversSection',
        'PushSection',
        'SearchProjectionSection',
        'AuditSection',
        'PresenceSection',
        'BroadcastingSection',
        'WireSection',
        'PaginationSection',
        'ExtraDataSection',
        'MigrationsSection',
        'SpacesSection',
        'MessagesSection',
        'ContentFiltersSection',
        'ChannelTypesSection',
        'OperationsSection',
        'PluginsSection',
        'TenancySection',
        'HttpSection',
    ])->and(class_exists('Chatom\\Configuration\\Internal\\Sections\\ModulesSection'))->toBeFalse();
    $compiled = (new SectionCompiler)->compile($sections, ['chatom' => require dirname(__DIR__, 3).'/packages/core/config/chatom.php'],
        new CompileContext('testing', 'sqlite', ['sqlite'], User::class, false));
    expect($compiled->get(MessageLimits::class)->maxLength)->toBe(4000);
});

it('rejects a non-model authentication fallback while compiling actor settings', function (string $fallback): void {
    (new SectionCompiler)->compile(
        [new ActorsSection],
        ['chatom' => ['actors' => []]],
        new CompileContext('testing', 'sqlite', ['sqlite'], $fallback, false),
    );
})->with([stdClass::class, 'MissingAuthenticationModel'])
    ->throws(InvalidConfigurationException::class, 'chatom.actors.user_model: must name a model class');
