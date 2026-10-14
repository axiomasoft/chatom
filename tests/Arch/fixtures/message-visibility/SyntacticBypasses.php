<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\MessageVisibility;

use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Space;
use Illuminate\Database\ConnectionInterface;

/** Seeded bypasses of the call-shaped gate (C10) for MessageVisibilityTest; never loaded. */
final class SyntacticBypasses
{
    public function __construct(
        private readonly MessageRepository $store,
        private readonly ?Pin $current,
        private readonly ConnectionInterface $connection,
        public readonly string $message = '',
    ) {}

    public function relationProperty(Pin $pin): ?Message
    {
        return $pin->message;
    }

    public function relationPropertyInClosure(array $pins): array
    {
        return array_map(static fn (Pin $row): ?Message => $row->message, $pins);
    }

    public function relationPropertyOfTypedProperty(): ?Message
    {
        return $this->current?->message;
    }

    public function rawWhere(Space $space): int
    {
        return $space->connection()->table('chatom_pins')->whereRaw('message_id in (select id from chatom_messages)')->count();
    }

    public function rawStatement(): array
    {
        return $this->connection->select('select id, body from chatom_messages where status = ?', ['sent']);
    }

    public function rawInterpolated(string $prefix): int
    {
        return $this->connection->scalar("select count(*) from {$prefix}_messages");
    }

    public function lookupThroughAnotherName(string $id): ?Message
    {
        return $this->store->find($id);
    }

    public function plainProperty(): string
    {
        return $this->message;
    }

    public function rawWithoutMessages(): array
    {
        return $this->connection->select('select count(*) from chatom_pins');
    }

    public function propertyOfAnotherType(Space $space): mixed
    {
        return $space->message;
    }
}
