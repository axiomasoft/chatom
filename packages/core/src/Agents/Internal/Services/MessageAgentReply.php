<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Support\Internal\CanonicalJson;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final class MessageAgentReply implements AgentReply
{
    private int $sequence = 0;

    /** @var array<string, true> */
    private array $messages = [];

    public function __construct(private readonly Messages $api, private readonly AgentTrigger $trigger) {}

    public function send(string $body): MessageId
    {
        $key = 'agent:'.$this->trigger->agent->type.':'.$this->trigger->agent->id.':'.$this->trigger->message->id->value;
        $number = $this->sequence++;

        if ($number > 0) {
            $key .= ':'.$number;
        }

        // Combined actor and message identities can exceed the 128-byte key budget.
        if (strlen($key) > 128) {
            $key = 'agent:'.hash('sha256', $key);
        }
        $result = $this->api->send(new SendMessage(
            channel: $this->trigger->channel,
            sender: $this->trigger->agent,
            content: MessageDocument::fromPlainText($body),
            space: $this->trigger->space,
            clientMessageId: $key,
            extraData: ['chatom.agent.depth' => $this->trigger->depth + 1],
        ));
        $this->messages[$result->message->id->value] = true;

        return $result->message->id;
    }

    public function draft(string $body): MessageId
    {
        return $this->send($body);
    }

    public function revise(MessageId $message, string $body): void
    {
        if (! isset($this->messages[$message->value])) {
            throw new LogicException('An agent reply may revise only messages produced by this reply.');
        }
        $current = $this->api->find(new FindMessage($message, $this->trigger->space));
        $content = MessageDocument::fromPlainText($body);

        // Stored content may come back with its object keys reordered (MySQL JSON).
        if (CanonicalJson::of($current->content->toArray()) === CanonicalJson::of($content->toArray())) {
            return;
        }
        $this->api->edit(new EditMessage(
            message: $message,
            actor: $this->trigger->agent,
            content: $content,
            expectedRevision: $current->revision,
            space: $this->trigger->space,
        ));
    }

    public function edit(MessageId $message, string $body): void
    {
        $this->revise($message, $body);
    }
}
