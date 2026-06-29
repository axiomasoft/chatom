<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums;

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
    case MessageRead = 'message.read';
}
