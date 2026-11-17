<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RepositoryMessageLookup implements MessageLookup
{
    public function __construct(private MessageRepository $messages) {}

    public function find(string $id, ?string $space = null): ?Message
    {
        return $this->messages->find(id: $id, space: $space);
    }
}
