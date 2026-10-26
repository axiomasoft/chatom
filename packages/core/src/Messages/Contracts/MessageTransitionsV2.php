<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageTransitionResult;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Operations\Pipeline\OperationContext;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageTransitionsV2
{
    public function lock(OperationContext $context, LockedChannel $channel, MessageId $message): LockedMessage;

    public function transition(OperationContext $context, AuthorizedChannel $channel, LockedMessage $locked, TransitionMessageStatus $command): MessageTransitionResult;
}
