<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Providers\EloquentUserProvider;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;

final class ActorsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.actors';
    }

    public function settingsClass(): string
    {
        return ActorSettings::class;
    }

    public function compile(ConfigReader $config): ActorSettings
    {
        $providers = $config->classList('providers', [EloquentUserProvider::class], ActorProvider::class);
        $model = $config->nullableClassName('user_model', null, Model::class) ?? $config->context()->userModelFallback;

        if ($model === null) {
            $config->fail('user_model', 'must be set when auth.providers.users.model is not');
        }

        return new ActorSettings($providers === [] ? [EloquentUserProvider::class] : $providers, $model ?? User::class, $config->string('default_type', 'user', pattern: '/^[a-z][a-z0-9_-]*$/'));
    }
}
