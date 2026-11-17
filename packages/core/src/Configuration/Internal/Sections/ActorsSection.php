<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Providers\EloquentUserProvider;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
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
        $providers = $config->classList('providers', [EloquentUserProvider::class], ActorProvider::class, doc: 'ActorProvider classes, one per stable actor type.');
        $model = $config->nullableClassName('user_model', null, Model::class, doc: 'Model of the built-in user actor provider; null falls back to auth.providers.users.model.') ?? $config->context()->userModelFallback;

        if ($model === null) {
            $config->fail('user_model', 'must be set when auth.providers.users.model is not');
        }

        if ($model !== null && ! is_a($model, Model::class, true)) {
            $config->fail('user_model', 'must name a model class');
            $model = null;
        }

        return new ActorSettings($providers === [] ? [EloquentUserProvider::class] : $providers, $model ?? User::class);
    }
}
