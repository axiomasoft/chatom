<?php

declare(strict_types=1);

namespace Chatom\Enums\Webhooks;

/**
 * Domain events delivered to webhook endpoints. The backing value is the wire
 * name carried in the delivery payload and matched against endpoint subscriptions.
 */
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
