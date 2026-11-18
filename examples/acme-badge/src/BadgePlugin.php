<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Acme\ChatomBadge\Delivery\BadgeNotificationHandler;
use Acme\ChatomBadge\Drivers\BadgeDriverFactory;
use Acme\ChatomBadge\Events\BadgeAwarded;
use Acme\ChatomBadge\Messages\BadgeContributor;
use Acme\ChatomBadge\Nodes\BadgeCodec;
use Acme\ChatomBadge\Nodes\V1ToV2;
use Acme\ChatomBadge\Operations\AwardBadgeCommand;
use Acme\ChatomBadge\Operations\AwardBadgeStages;
use Acme\ChatomBadge\Operations\BadgeReceiptPolicy;
use Acme\ChatomBadge\Operations\RecordBadgeAward;
use Acme\ChatomBadge\Repair\BadgeAwardsRebuilder;
use Acme\ChatomBadge\Schema\BadgeSchemaComponent;
use Acme\ChatomBadge\Stages\AnnounceBadges;
use Acme\ChatomBadge\Stages\RecordBadges;
use Acme\ChatomBadge\Stages\RejectEmptyBadge;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Http\RouteContribution;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class BadgePlugin implements ChatomExtension, ExtensionPlugin, WithSchema, WithSlots
{
    use ContributesToSlots;
    use OwnsSchema;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'acme.badge', version: '1.0.0', requires: ['chatom.core'], resourceRoot: dirname(__DIR__).'/resources');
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

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->node(self::node())
            ->schemaDefinition(new SchemaDefinition('acme_badge', BadgeSchemaComponent::class))
            ->stage(self::validationStage())
            ->stage(StageDefinition::make('badge.record')->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->handledBy(RecordBadges::class))
            ->stage(StageDefinition::make('badge.announce')->for('message.send')->in(Phase::AfterCommit)
                ->after(CoreStages::DISPATCH_EVENTS)->effects(Effects::Dispatch)->handledBy(AnnounceBadges::class))
            ->eventFamily(new EventFamily(
                family: BadgeAwarded::FAMILY, wireKey: BadgeAwarded::FAMILY,
                kind: EventKind::InProcess, audience: EventAudience::Process,
                schema: BadgeAwarded::FAMILY,
                revisionScope: 'message', recovery: 'none', owner: 'acme.badge',
            ))
            ->messageContributorDefinition(new MessageContributorDefinition('acme_badges', BadgeContributor::class, ['acme_badges']))
            ->rebuilderDefinition(new RebuilderDefinition('PRJ-ACME-BADGE-AWARDS', BadgeAwardsRebuilder::class))
            ->driver(DriverKind::Search, 'acme', BadgeDriverFactory::class)
            ->driver(DriverKind::Broadcast, 'acme', BadgeDriverFactory::class)
            ->driver(DriverKind::Push, 'acme', BadgeDriverFactory::class)
            ->routeGroup(new RouteContribution('acme.badge.api', dirname(__DIR__).'/routes/api.php'))
            ->operation(OperationDefinition::make('acme.badge.award')->command(AwardBadgeCommand::class)->receipts(BadgeReceiptPolicy::class))
            ->eventFamily(new EventFamily(
                family: RecordBadgeAward::FAMILY, wireKey: RecordBadgeAward::FAMILY,
                kind: EventKind::DomainFact, audience: EventAudience::Shared,
                schema: RecordBadgeAward::FAMILY, revisionScope: 'award', recovery: 'projection-rebuild',
                owner: 'acme.badge', viewerFields: ['viewer', 'unread_count', 'permissions'],
                wireType: RecordBadgeAward::FAMILY,
                recipientPolicy: EventRecipientPolicy::Channel,
            ))
            ->delivery(new DeliveryDefinition('acme.badge.notify', BadgeNotificationHandler::class, 1, [1]));

        foreach ([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist, Phase::Project] as $phase) {
            $registrar->stage(StageDefinition::make('acme.badge.'.$phase->value)->for('acme.badge.award')->in($phase)
                ->effects(in_array($phase, [Phase::Persist, Phase::Project], true) ? Effects::Db : Effects::None)
                ->handledBy(AwardBadgeStages::class));
        }
        $registrar->stage(StageDefinition::make('acme.badge.record')->for('acme.badge.award')->in(Phase::Record)
            ->effects(Effects::Db)->handledBy(RecordBadgeAward::class));
    }

    public function tablePrefix(): string
    {
        return '';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return ['badge_awards', 'badge_award_projection'];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [BadgeSchemaComponent::class];
    }

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'search.acme', 'implementation' => BadgeDriverFactory::class, 'key' => 'search.acme'],
            ['slot' => DriverFactory::class, 'id' => 'broadcast.acme', 'implementation' => BadgeDriverFactory::class, 'key' => 'broadcast.acme'],
            ['slot' => DriverFactory::class, 'id' => 'push.acme', 'implementation' => BadgeDriverFactory::class, 'key' => 'push.acme'],
        ];
    }
}
