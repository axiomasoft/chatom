<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/**
 * A third-party channel operation (`seat-ops.post`) that decides through the public Authorizer only: Authorize before
 * the transaction, then Reauthorize on its own channel lock (channel first, then the seat the Authorizer reads in the
 * runner's decision frame). The lock-order and enclosing-snapshot contract tests run it beside the core operations.
 */
final class SeatOpsPlugin implements ChatomExtension, ExtensionPlugin
{
    public const string OPERATION = 'seat-ops.post';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.seat-ops');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->operation(OperationDefinition::make(self::OPERATION)->command(SeatPostCommand::class))
            ->stage(StageDefinition::make('seat-ops.authorize')->for(self::OPERATION)->in(Phase::Authorize)->handledBy(AuthorizeSeatPost::class))
            ->stage(StageDefinition::make('seat-ops.reauthorize')->for(self::OPERATION)->in(Phase::Reauthorize)->handledBy(AuthorizeSeatPost::class))
            ->stage(StageDefinition::make('seat-ops.persist')->for(self::OPERATION)->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistSeatPost::class));
    }
}
