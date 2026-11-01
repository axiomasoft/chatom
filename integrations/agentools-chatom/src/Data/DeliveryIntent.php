<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;

/** Immutable visible owner export. Owner persistence/encryption/expiry are required outside this adapter. */
final readonly class DeliveryIntent
{
    public function __construct(public ?string $tenant, public SpaceId $space, public ChannelId $destination,
        public string $responseRef, public ResponseIdentity $response, public MessageDocument $content,
        public IncomingInput $input, public string $policyRevision, public string $part = 'final', public string $kind = 'text')
    {
        foreach ([$responseRef, $policyRevision, $part, $kind] as $id) {
            Shape::id($id);
        }

        if ($space->value !== $input->space->value || $tenant !== $input->tenant || $response->assistant !== $input->target->assistant
            || $destination->value !== $input->source->channelId()) {
            throw new BridgeFailure('INTENT_SCOPE_INVALID');
        }
    }

    public function key(): string
    {
        return 'ai:'.BridgeKeys::hash(['v' => 1, 'tenant' => BridgeKeys::tenant($this->tenant), 'space' => $this->space->value,
            'destination' => $this->destination->value, 'assistant' => $this->response->assistant, 'turn' => $this->response->turn,
            'response_version' => $this->response->version, 'kind' => $this->kind, 'part' => $this->part]);
    }

    public function hash(): string
    {
        return BridgeKeys::hash($this->export());
    }

    /** @return array<string, mixed> The exact existing hash preimage, without an additional content copy. */
    public function export(): array
    {
        return ['v' => 1, 'key' => $this->key(), 'response_ref' => $this->responseRef,
            'response' => $this->response->toArray(), 'content' => $this->content->toArray(),
            'input' => $this->input->toArray(), 'policy_revision' => $this->policyRevision];
    }

    /** @param array<string, mixed> $data Owner-encrypted text/final export, never a public client deserializer. */
    public static function restore(array $data): self
    {
        Shape::keys($data, ['v', 'key', 'response_ref', 'response', 'content', 'input', 'policy_revision']);

        if ($data['v'] !== 1) {
            throw new BridgeFailure('INTENT_EXPORT_INVALID');
        }
        $input = IncomingInput::fromArray(Shape::record($data['input']));
        $intent = new self($input->tenant, $input->space, ChannelId::from($input->source->channelId()),
            Shape::id($data['response_ref']), ResponseIdentity::fromArray(Shape::record($data['response'])),
            MessageDocument::fromArray(Shape::record($data['content'])), $input, Shape::id($data['policy_revision']));

        if ($intent->key() !== $data['key']) {
            throw new BridgeFailure('INTENT_EXPORT_INVALID');
        }

        return $intent;
    }

    public function command(string $fence): SendMessage
    {
        return new SendMessage($this->destination, ActorRef::of(AssistantProvider::TYPE, $this->response->assistant),
            $this->content, $this->space, $this->key(), replyTo: MessageId::from($this->input->source->id),
            contributions: [ResponseBinding::KEY => [new ResponseBinding($this->response)],
                DeliveryAttempt::KEY => [new DeliveryAttempt($this, $fence)]]);
    }
}
