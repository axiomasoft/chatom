<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Bootstrap;

use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Http\Enums\EndpointGroup;
use Chatom\Messages\Models\Message;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\Facades\Gate;

/**
 * HTTP boot only: middleware alias, route loading and the Gate fallback policies.
 * Per-space authorization stays in the domain; this does not add a separate policy provider.
 */
final class HttpBootstrap
{
    /** @param Closure(string): void $loadRoutesFrom */
    public static function boot(Application $app, string $routesRoot, Closure $loadRoutesFrom): void
    {
        self::routes($app, $routesRoot, $loadRoutesFrom);
        self::policies();
    }

    /** @param Closure(string): void $loadRoutesFrom */
    private static function routes(Application $app, string $routesRoot, Closure $loadRoutesFrom): void
    {
        /** @var Router $router */
        $router = $app->make('router');

        $router->aliasMiddleware('chatom.user', ResolveChatomUser::class);

        $settings = $app->make(RouteSettings::class);

        if (! $settings->enabled) {
            return;
        }

        $loadRoutesFrom($routesRoot.'/api.php');

        $routes = [
            ...$app->make(RuntimeDefinitions::class)->plugins->routes,
            ...array_map(static fn (EndpointGroup $group): string => $routesRoot.'/endpoints/'.$group->value.'.php', $settings->endpoints),
        ];

        if ($routes !== [] && ! call_user_func([$app, 'routesAreCached'])) {
            new RouteRegistrar($router)->prefix($settings->prefix)
                ->middleware([...$settings->middleware, 'chatom.user'])
                ->name('chatom.')
                ->group(static function (Router $router) use ($routes): void {
                    foreach ($routes as $file) {
                        $router->group([], $file);
                    }
                });
        }
    }

    /**
     * Register the default channel/message policies on the Gate as a generic
     * fallback: it lets a consumer whose actor is also Authenticatable use
     * Gate::authorize. The headless controller path resolves the policy per space
     * (SpacePolicyResolver), so a space's policy override applies there, not on the
     * Gate binding — acceptable for v1.
     */
    private static function policies(): void
    {
        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Message::class, MessagePolicy::class);
    }
}
