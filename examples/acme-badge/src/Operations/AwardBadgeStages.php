<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Operations;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

/** Each registered phase has one bounded task; writes only acme-owned tables. */
final readonly class AwardBadgeStages implements Stage
{
    public function __construct(
        private ChannelAccess $channels,
        private MessageSnapshotReader $messages,
        private MessageTransitionsV2 $locks,
        private MessageAccess $access,
        private SpaceDefinitions $spaces,
        private DatabaseManager $database,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof AwardBadgeCommand) {
            throw new LogicException('BADGE_COMMAND_REQUIRED');
        }

        if ($context->phase() === Phase::Authorize) {
            $message = $this->messages->find($context->space(), MessageId::from($command->messageId));
            abort_if($message === null || ! $this->channels->view($context->space(), $message->channel, $context->actor()), 404);
            abort_unless($this->channels->decide($context->space(), $message->channel, $context->actor(), ChannelAction::SendMessage)->allowed, 403);
            $context->put($message);
        } elseif ($context->phase() === Phase::Lock) {
            $channel = $this->channels->lock($context, $context->get(MessageSnapshot::class)->channel);
            $context->put($channel);
            $context->put($this->locks->lock($context, $channel, MessageId::from($command->messageId)));
        } elseif ($context->phase() === Phase::Reauthorize) {
            $channel = $this->channels->reauthorize($context, $context->get(LockedChannel::class), ChannelAction::SendMessage, ChannelAccessIntent::Write);
            $this->access->requireVisible($context, $channel, $context->get(LockedMessage::class), MessageVisibilityRequirement::Stream);
        } elseif ($context->phase() === Phase::Persist) {
            $space = $this->spaces->get($context->space());
            $query = $this->database->connection($context->connection())->table($space->table('badge_awards'));
            $existing = (clone $query)->where('message_id', $command->messageId)->where('instance_id', $command->instanceId)->first();
            abort_if($existing !== null && $existing->title !== $command->title, 409, 'BADGE_AWARD_CONFLICT');
            $occurred = $existing === null ? new DateTimeImmutable : new DateTimeImmutable((string) $existing->awarded_at);
            $context->put(new BadgeAwardedFact(
                BadgeAwardedFact::identity($context->space()->value, $command->messageId, $command->instanceId),
                $command->messageId, $command->instanceId, $command->title, $context->space()->value, $occurred->format(DATE_ATOM),
            ));

            if ($existing !== null) {
                $context->markUnchanged();

                return;
            }
            $query->insert(['message_id' => $command->messageId, 'instance_id' => $command->instanceId,
                'title' => $command->title, 'awarded_at' => $occurred->format('Y-m-d H:i:s')]);
        } elseif ($context->phase() === Phase::Project) {
            $fact = $context->get(BadgeAwardedFact::class);
            $space = $this->spaces->get($context->space());
            $this->database->connection($context->connection())->table($space->table('badge_award_projection'))->insert([
                'message_id' => $fact->messageId, 'instance_id' => $fact->instanceId, 'title' => $fact->title,
            ]);
        }
    }
}
