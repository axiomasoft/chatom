<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\MessageVisibility;

use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;

/** Seeded violations for MessageVisibilityTest; never loaded. */
final class UnnarrowedReads
{
    public function __construct(private readonly object $messages) {}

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

    public function decides(): ReadVisibilityRule
    {
        return ReadVisibilityRule::decided(true);
    }

    public function narrowed(Space $space): int
    {
        return ReadVisibilityRule::stream()->constrain($this->factory($space)->newQuery()) ?? 0;
    }

    public function relation(Message $reply): ?Message
    {
        return $reply->replyTo()->first();
    }

    public function lookup(string $id): mixed
    {
        return $this->messages->find($id);
    }

    public function gated(string $id): mixed
    {
        return $this->visibleMessageOrFail($this->messages->find($id), $id);
    }

    private function visibleMessageOrFail(mixed $message, string $id): mixed
    {
        return $message ?? $id;
    }
}
