<?php

declare(strict_types=1);

namespace Acme\Board;

use Acme\Board\Data\CreateTopic;
use Acme\Board\Internal\Pipeline\AuthorizeCreateTopic;
use Acme\Board\Internal\Pipeline\PersistCreateTopic;
use Acme\Board\Internal\Schema\BoardSchemaComponent;
use Acme\Board\Internal\Schema\BoardThreadsSchemaComponent;
use Acme\Board\Internal\Sections\BoardSection;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/**
 * A board of topics: its own channel type and space, and the operation that opens a topic. The board lists its channel
 * type in the threads package's `channel_types` to have its topics discussed there; it asks for the threads tables by
 * switching the `acme_threads` capability on in its space.
 */
final class BoardPlugin implements ChatomExtension, ExtensionPlugin
{
    public const string ID = 'acme.board';

    public const string TYPE = 'board_topic';

    public const string CREATE_TOPIC = 'board.create-topic';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: self::ID);
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->configDefinitions(new ConfigSectionDefinition('acme-board', BoardSection::class))
            ->schemaDefinition(new SchemaDefinition('acme_board', BoardSchemaComponent::class))
            ->schemaDefinition(new SchemaDefinition('acme_board_threads', BoardThreadsSchemaComponent::class))
            ->channelType(self::TYPE, self::channelType())
            ->spaceDefinition(new SpaceDefinition(BoardSpaceProvider::SPACE, BoardSpaceProvider::class))
            ->operation(OperationDefinition::make(self::CREATE_TOPIC)->command(CreateTopic::class))
            ->stage(StageDefinition::make('acme-board.authorize-create-topic')->for(self::CREATE_TOPIC)->in(Phase::Authorize)->handledBy(AuthorizeCreateTopic::class))
            ->stage(StageDefinition::make('acme-board.reauthorize-create-topic')->for(self::CREATE_TOPIC)->in(Phase::Reauthorize)->handledBy(AuthorizeCreateTopic::class))
            ->stage(StageDefinition::make('acme-board.persist-create-topic')->for(self::CREATE_TOPIC)->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistCreateTopic::class));
    }

    /** Threaded topic: members write, edit and delete their own messages and react; owners do everything. */
    public static function channelType(): ChannelTypeDefinition
    {
        $member = [ChannelAction::SendMessage, ChannelAction::EditOwnMessage, ChannelAction::DeleteOwnMessage, ChannelAction::AddReaction];

        return new ChannelTypeDefinition(
            typingEvents: false,
            readEvents: false,
            reactions: true,
            threads: true,
            grants: [
                MemberRole::Owner->value => self::values(ChannelAction::cases()),
                MemberRole::Moderator->value => self::values([...$member, ChannelAction::DeleteAnyMessage]),
                MemberRole::Member->value => self::values($member),
                MemberRole::Guest->value => self::values([ChannelAction::AddReaction]),
            ],
        );
    }

    /**
     * @param  list<ChannelAction>  $actions
     * @return list<string>
     */
    private static function values(array $actions): array
    {
        return array_map(static fn (ChannelAction $action): string => $action->value, $actions);
    }
}
