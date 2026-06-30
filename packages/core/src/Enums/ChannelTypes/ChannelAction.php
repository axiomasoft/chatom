<?php

declare(strict_types=1);

namespace Chatom\Enums\ChannelTypes;

/**
 * A grantable capability within a channel. The matrix of which MemberRole may
 * perform which ChannelAction is declared per channel type in a
 * ChannelTypeDefinition; this enum only names the actions.
 */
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
}
