<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** §Ex-4 acceptance fixture: plugin `test.ops` with the operation `ops.touch` (Authorize + Persist). */
final class OpsPlugin implements ChatomExtension, ExtensionPlugin
{
    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.ops');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->operation(OperationDefinition::make('ops.touch')->receipts(TouchReceipts::class)->command(TouchCommand::class))
            ->stage(StageDefinition::make('ops.authorize')->for('ops.touch')->in(Phase::Authorize)->handledBy(AuthorizeTouch::class))
            ->stage(StageDefinition::make('ops.reauthorize')->for('ops.touch')->in(Phase::Reauthorize)->handledBy(AuthorizeTouch::class))
            ->stage(StageDefinition::make('ops.persist')->for('ops.touch')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistTouch::class));
    }
}
