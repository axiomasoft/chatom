<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;

/** Lock through core ports only; all Forum row writes remain in the owner Persist. */
final readonly class LockPostAuthority implements Stage
{
    public function __construct(private ChannelAccess $channels, private MessageTransitionsV2 $messages, private MessageAccess $visibility) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if ($context->phase() === Phase::Lock) {
            $channel = $this->channels->lock($context, $command->channel->id);
            $context->put($channel);
            $id = match ($context->operation()) {
                ForumPlugin::ACCEPT_ANSWER => $command->messageId,
                ForumPlugin::RESOLVE_FLAG => StoredValue::string($command->flag->getAttribute('message_id')),
                default => $command->message->id->value,
            };
            $context->put($this->messages->lock($context, $channel, MessageId::from($id)));

            return;
        }
        $action = match ($context->operation()) {
            ForumPlugin::ACCEPT_ANSWER => ForumAction::AcceptAnswer,
            ForumPlugin::CAST_VOTE => ChannelAction::InteractWithExtension,
            ForumPlugin::FLAG_POST => null,
            default => ChannelAction::DeleteAnyMessage,
        };
        $write = in_array($context->operation(), [ForumPlugin::ACCEPT_ANSWER, ForumPlugin::CAST_VOTE, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST], true);
        $authorized = $context->has(AuthorizedChannel::class) ? $context->get(AuthorizedChannel::class)
            : $this->channels->reauthorize($context, $context->get(LockedChannel::class), $action, $write ? ChannelAccessIntent::Write : ChannelAccessIntent::Read);
        $this->visibility->requireVisible($context, $authorized, $context->get(LockedMessage::class), in_array($context->operation(), [ForumPlugin::ACCEPT_ANSWER, ForumPlugin::CAST_VOTE], true) ? MessageVisibilityRequirement::Stream : MessageVisibilityRequirement::Viewer);

        if (! $context->has(AuthorizedChannel::class)) {
            $context->put($authorized);
        }
    }
}
