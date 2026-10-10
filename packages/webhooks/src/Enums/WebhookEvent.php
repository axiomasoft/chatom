<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums;

use Chatom\Attributes\Api;

/**
 * Events an endpoint can subscribe to. The values are the wire names of the
 * outbox events and stay identical to them (a test pins the two lists).
 */
#[Api(since: '1.0')]
enum WebhookEvent: string
{
    case MessageCreated = 'message.created';
    case MessageUpdated = 'message.updated';
    case MessageDeleted = 'message.deleted';
    case ChannelCreated = 'channel.created';
    case ChannelUpdated = 'channel.updated';
    case MemberAdded = 'member.added';
    case MemberRemoved = 'member.removed';
    case ReactionAdded = 'reaction.added';
    case ReactionRemoved = 'reaction.removed';
    case MessageRead = 'message.read';
    case MessagePinned = 'message.pinned';
    case MessageUnpinned = 'message.unpinned';
    case ChannelArchived = 'channel.archived';
    case MemberRoleChanged = 'member.role_changed';
    case ExtensionUpdated = 'extension.updated';
}
