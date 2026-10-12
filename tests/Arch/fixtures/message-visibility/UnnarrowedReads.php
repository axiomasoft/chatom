<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\MessageVisibility;

use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;

/** Seeded violations for MessageVisibilityTest; never loaded. */
final class UnnarrowedReads
{
    private function factory(Space $space): Message
    {
        $class = $space->model('message');

        return new $class;
    }

    public function byHelper(Space $space): int
    {
        return $this->factory($space)->newQuery()->count();
    }

    public function byStatus(Message $message): bool
    {
        return $message->status === MessageStatus::Hidden;
    }

    public function byTable(Space $space): int
    {
        return $space->connection()->table($space->table('messages'))->count();
    }

    public function decides(): MessageVisibility
    {
        return MessageVisibility::decided(true);
    }

    public function narrowed(Space $space): int
    {
        return MessageVisibility::stream()->constrain($this->factory($space)->newQuery()) ?? 0;
    }

    public function relation(Message $reply): ?Message
    {
        return $reply->replyTo()->first();
    }
}
