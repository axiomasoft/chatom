<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Acme\ChatomBadge\Drivers\BadgeDriverFactory;
use Acme\ChatomBadge\Events\BadgeAwarded;
use Acme\ChatomBadge\Messages\BadgeContributor;
use Acme\ChatomBadge\Nodes\BadgeCodec;
use Acme\ChatomBadge\Nodes\V1ToV2;
use Acme\ChatomBadge\Repair\BadgeAwardsRebuilder;
use Acme\ChatomBadge\Schema\BadgeSchemaComponent;
use Acme\ChatomBadge\Stages\AnnounceBadges;
use Acme\ChatomBadge\Stages\RecordBadges;
use Acme\ChatomBadge\Stages\RejectEmptyBadge;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventFamily;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

final class BadgePlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.badge', resourceRoot: dirname(__DIR__).'/resources');
    }

    public static function node(): NodeDefinition
    {
        return NodeDefinition::make('acme.badge')->kind(NodeKind::Inline)
            ->version(2)->codec(BadgeCodec::class)->upgraders(V1ToV2::class);
    }

    public static function validationStage(): StageDefinition
    {
        return StageDefinition::make('badge.reject-empty')->for('message.send')->in(Phase::Validate)
            ->after(CoreStages::VALIDATE_CONTENT)->handledBy(RejectEmptyBadge::class);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->node(self::node())
            ->schema(BadgeSchemaComponent::class)
            ->stage(self::validationStage())
            ->stage(StageDefinition::make('badge.record')->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->handledBy(RecordBadges::class))
            ->stage(StageDefinition::make('badge.announce')->for('message.send')->in(Phase::AfterCommit)
                ->after(CoreStages::DISPATCH_EVENTS)->effects(Effects::External)->handledBy(AnnounceBadges::class))
            ->eventFamily(new EventFamily(
                family: BadgeAwarded::FAMILY, wireKey: BadgeAwarded::FAMILY,
                kind: EventKind::InProcess, audience: EventAudience::Process,
                schema: BadgeAwarded::FAMILY,
                revisionScope: 'message', recovery: 'none', owner: 'acme.badge',
            ))
            ->messageContributor(BadgeContributor::class)
            ->rebuilder(BadgeAwardsRebuilder::class)
            ->driver(DriverKind::Search, 'acme', BadgeDriverFactory::class)
            ->driver(DriverKind::Broadcast, 'acme', BadgeDriverFactory::class)
            ->driver(DriverKind::Push, 'acme', BadgeDriverFactory::class)
            ->routes(__DIR__.'/../routes/api.php');
    }
}
