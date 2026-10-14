<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Contracts\SettingsLookup;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use UnexpectedValueException;

/**
 * Registers the forum plugin and the Laravel resources of its own config key; every contribution to chatom — config
 * sections, schema, channel type, space, stages, operations, routes, commands — is the plugin's declaration.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ForumServiceProvider extends ServiceProvider
{
    /**
     * The channel-type name this package owns.
     */
    public const string TYPE = ForumPlugin::TYPE;

    public const array CONFIG_SECTIONS = ForumPlugin::CONFIG_SECTIONS;

    /** Whether `chatom.modules` lists this module; an inactive module registers and boots nothing. */
    private bool $active = false;

    /** Container key chatom:schema:status reads: spaces of inactive modules (their journal rows are installed-inactive, D13). */
    /** The space name of the config default; a renamed space is read from config only while the module is active. */
    private const string DEFAULT_SPACE = 'forum';

    private const string OFFERED_SPACES = 'chatom.modules.offered-spaces';

    public function register(): void
    {
        $this->active = Plugins::module($this->app, ForumPlugin::class);

        if (! $this->active) {
            $this->offerInactiveSpace();

            return;
        }

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-forum.php', 'chatom-forum');
        // The schema component is built from the compiled sections (definitions compile before any container service).
        $this->app->bind(static function (Application $app, array $parameters): ForumSchemaComponent {
            $sections = $parameters['sections'] ?? null;

            if (! $sections instanceof SettingsLookup) {
                throw new UnexpectedValueException('Forum schema requires compiled settings.');
            }

            return new ForumSchemaComponent($sections->get(ForumSettings::class)->space);
        });
    }

    public function boot(): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-forum.php' => config_path('chatom-forum.php')], 'chatom-forum-config');
        }
    }

    /**
     * An inactive module still names its space (D33): its journal rows stay installed-inactive, not orphaned. Not
     * registration (D8): the key only carries a name, nothing is bound, booted or resolved.
     */
    private function offerInactiveSpace(): void
    {
        $offered = $this->app->bound(self::OFFERED_SPACES) ? $this->app->make(self::OFFERED_SPACES) : [];
        $this->app->instance(self::OFFERED_SPACES, [...(is_array($offered) ? $offered : []), self::DEFAULT_SPACE]);
    }
}
