<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Contributes send rules, payload objects and view fields of a plugin to messages. The view fields come in one batch
 * per space and page, not through relations on core models.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageContributor
{
    /** Unique owner key; a reserved core field name is rejected when the plugin graph compiles. */
    public function key(): string;

    /** @return array<string, mixed> Laravel rules for the owner's send-payload keys */
    public function sendRules(): array;

    public function contentKey(): string;

    /**
     * @param  array<string, mixed>  $validated
     * @return list<object>
     */
    public function fromValidated(array $validated): array;

    /**
     * The fields the owner adds to the views of $messages, read for the whole page with a bounded number of queries.
     * Core calls it once per space and page with the messages whose content is shown; a message without owned fields
     * may be absent from the result. A field named like a core field of the message wire is rejected.
     *
     * @param  list<Message>  $messages
     *
     * @deprecated 1.0 MessageViewContributor::hydrate. Host-only model hydration; unreleased announcement, no removal scheduled.
     *
     * @return array<string, array<string, mixed>> message id => the owner's fields
     */
    public function hydrate(Space $space, array $messages): array;
}
