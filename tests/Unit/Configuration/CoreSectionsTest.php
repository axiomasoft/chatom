<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Sections\ActorsSection;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Illuminate\Foundation\Auth\User;

it('compiles all twenty-one core sections with bounded message defaults', function (): void {
    $sections = array_map(static fn (string $class): object => new $class, ChatomServiceProvider::CONFIG_SECTIONS);
    expect($sections)->toHaveCount(21);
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
