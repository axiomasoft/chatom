<?php

declare(strict_types=1);

namespace Chatom\Channels\Enums;

use Chatom\Attributes\Spi;

/**
 * A grantable capability within a channel. The matrix of which MemberRole may
 * perform which ChannelAction is declared per channel type in a
 * ChannelTypeDefinition; this enum only names the actions.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum ChannelAction: string
{
    case SendMessage = 'send_message';
    case EditOwnMessage = 'edit_own_message';
    case DeleteOwnMessage = 'delete_own_message';
    case DeleteAnyMessage = 'delete_any_message';
    case AddMembers = 'add_members';
    case RemoveMembers = 'remove_members';
    case UpdateChannel = 'update_channel';
    case PinMessage = 'pin_message';
    case MuteMembers = 'mute_members';
    case AddReaction = 'add_reaction';
    case InteractWithExtension = 'interact_with_extension';

    // Forum actions (axiomasoft/chatom-forum). Named here on the core action axis so the
    // forum_topic channel type expresses its grants through the same typed
    // matrix every other type uses — no parallel permission system.
    case CreateTopic = 'create_topic';
    case AcceptAnswer = 'accept_answer';
    case ManageTags = 'manage_tags';
}
