<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Acme\ChatomBadge\Events\BadgeAwarded;
use Acme\ChatomBadge\Schema\BadgeSchemaComponent;
use Acme\ChatomBadge\Stages\AnnounceBadges;
use Acme\ChatomBadge\Stages\RecordBadges;
use Acme\ChatomBadge\Stages\RejectEmptyBadge;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventFamily;
use Chatom\Http\RouteContribution;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class BadgePlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'acme.badge', resourceRoot: dirname(__DIR__).'/resources');
    }

    public static function node(): NodeDefinition
    {
        return NodeDefinition::make('acme.badge')->kind(NodeKind::Inline)->codec(ConsumerV1Codec::class);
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
            ->routeGroup(new RouteContribution('acme.badge.api', __DIR__.'/../routes/api.php'));
    }
}

// V1 node fixture using the current event registrar; installed only in the disposable consumer while seeding old messages.
final class ConsumerV1Codec implements NodeCodec
{
    public function decode(array $data): MessageNodePayload
    {
        if (array_keys($data) !== ['label'] || ! is_string($data['label'])) {
            throw new NodePayloadException('badge_payload_invalid', 'label');
        }

        return new ConsumerV1Payload($data['label']);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $payload->toArray();
    }
}
final readonly class ConsumerV1Payload implements MessageNodePayload
{
    public function __construct(public string $label) {}

    public static function fromArray(array $data): self
    {
        return new self($data['label']);
    }

    public function toArray(): array
    {
        return ['label' => $this->label];
    }

    public function rules(): array
    {
        return ['label' => ['required', 'string', 'max:80']];
    }
}
