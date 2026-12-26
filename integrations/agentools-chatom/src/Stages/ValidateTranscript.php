<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Stages;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\PinnedSourceVerifier;
use AgenTools\Chatom\Contracts\ReferenceResponseAuthority;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\ResponseBinding;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\Shape;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\Voice\FinalTranscript;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class ValidateTranscript implements Stage
{
    private PinnedSourceVerifier $pinned;

    public function __construct(
        private ResponseAuthority $authority,
        private SourceAccess $sources,
        private MessageSnapshotReader $messages,
        private BridgeScope $scope,
    ) {
        $this->pinned = new PinnedSourceVerifier($messages);
    }

    public function handle(OperationContext $context): void
    {
        try {
            $this->validate($context);
        } catch (NodePayloadException $exception) {
            throw new MessageRejectedException(new TranscriptRejection($exception->reason));
        }
    }

    private function validate(OperationContext $context): void
    {
        $command = $context->command();

        if ($command instanceof MessageContentData && $this->assertContentConstraints($context, $command)) {
            return;
        }

        if (! $command instanceof MessagePipeData) {
            return;
        }

        $this->assertFinalTranscriptContribution($context, $command);

        ['responses' => $responses, 'references' => $references, 'pins' => $pins] = $this->extractTranscriptNodes($command);
        $bindings = $command->contributions()[ResponseBinding::KEY] ?? [];

        if ($responses === [] && $bindings === [] && $references === []) {
            return;
        }

        $response = $this->assertAuthorizedResponse($context, $command, $responses, $bindings);

        if ($response->supersedes instanceof SourceReference) {
            $this->assertValidSupersedes($context, $command, $response);
            $references[] = $response->supersedes;
        }

        $this->assertSourcesAndPins($context, $command, $response, $references, $pins);
    }

    /**
     * Reject reserved `agentools` metadata and prevent edits touching transcript nodes.
     *
     * @return bool true when the operation is a validated message edit that needs no further send-time checks
     */
    private function assertContentConstraints(OperationContext $context, MessageContentData $command): bool
    {
        foreach (array_keys($command->extraData() ?? []) as $key) {
            if ($key === 'agentools' || str_starts_with($key, 'agentools.')) {
                throw new NodePayloadException('reserved_metadata');
            }
        }

        if ($context->operation() === 'message.edit') {
            foreach ([...($command->content()?->extensionNodes() ?? []), ...($command->storedContent()?->extensionNodes() ?? [])] as $attrs) {
                if (isset(TranscriptPlugin::CODECS[is_string($attrs['ext'] ?? null) ? $attrs['ext'] : ''])) {
                    throw new NodePayloadException('response_requires_new_message');
                }
            }

            return true;
        }

        return false;
    }

    private function assertFinalTranscriptContribution(OperationContext $context, MessagePipeData $command): void
    {
        $finals = $command->contributions()[FinalTranscript::KEY] ?? [];
        $key = $command instanceof MessageContentData ? $command->clientMessageId() : null;

        if ($finals === [] && ! str_starts_with($key ?? '', 'stt:')) {
            return;
        }

        $final = $finals[0] ?? null;

        if (count($finals) !== 1 || ! $final instanceof FinalTranscript
            || $key !== $final->command()->clientMessageId
            || ! $context->actor()->equals($final->speaker)
            || $command->channelId() !== $final->channel->value || $context->space()->value !== $final->space->value
            || $command->content()?->toArray() !== $final->command()->content->toArray()) {
            throw new NodePayloadException('reserved_client_key');
        }

        $this->scope->assert($final->tenant, $final->space, $final->space);
    }

    /**
     * @return array{
     *     responses: list<ResponseIdentity>,
     *     references: list<SourceReference>,
     *     pins: list<array{0: SourceReference, 1: int}>
     * }
     */
    private function extractTranscriptNodes(MessagePipeData $command): array
    {
        $responses = [];
        $references = [];
        $pins = [];

        foreach ($command->content()?->extensionNodes() ?? [] as $attrs) {
            $codecClass = TranscriptPlugin::CODECS[is_string($attrs['ext'] ?? null) ? $attrs['ext'] : ''] ?? null;

            if ($codecClass === null) {
                continue;
            }

            $attrs = Shape::atom($attrs);
            $codec = new $codecClass;

            if ($attrs['fallbackText'] !== $codec::FALLBACK || $attrs['disclosure'] !== 'owner') {
                throw new NodePayloadException('private_fallback_forbidden');
            }

            $data = $codec->decode($attrs['data'])->toArray();

            if ($attrs['ext'] === 'agentools.response') {
                $responses[] = ResponseIdentity::fromArray($data);
            } else {
                $reference = SourceReference::fromArray(Shape::record($data['source']));
                $references[] = $reference;

                if (isset($data['source_revision'])) {
                    if (! is_int($data['source_revision']) || $data['source_revision'] < 1) {
                        throw new NodePayloadException('source_revision_unavailable');
                    }
                    $pins[] = [$reference, $data['source_revision']];
                }
            }
        }

        return [
            'responses' => $responses,
            'references' => $references,
            'pins' => $pins,
        ];
    }

    /**
     * @param  list<ResponseIdentity>  $responses
     * @param  array<array-key, mixed>  $bindings
     */
    private function assertAuthorizedResponse(
        OperationContext $context,
        MessagePipeData $command,
        array $responses,
        array $bindings,
    ): ResponseIdentity {
        $binding = $bindings[0] ?? null;

        if (count($responses) !== 1 || count($bindings) !== 1 || ! $binding instanceof ResponseBinding
            || $binding->identity->toArray() !== $responses[0]->toArray()
            || $context->actor()->type !== AssistantProvider::TYPE || $context->actor()->id !== $responses[0]->assistant
            || ! $command->content() instanceof MessageDocument
            || ! $this->authority->permits($context->space(), ChannelId::from($command->channelId()), $context->actor(), $responses[0], $command->content())) {
            throw new NodePayloadException('untrusted_response');
        }

        return $responses[0];
    }

    private function assertValidSupersedes(
        OperationContext $context,
        MessagePipeData $command,
        ResponseIdentity $response,
    ): void {
        $supersedes = $response->supersedes;
        assert($supersedes instanceof SourceReference);

        if ($supersedes->channel !== $command->channelId()) {
            throw new NodePayloadException('invalid_supersedes');
        }

        $previous = $this->messages->find($context->space(), MessageId::from($supersedes->id));
        $prior = [];
        foreach ($previous?->content->extensionNodes() ?? [] as $priorAttrs) {
            if (($priorAttrs['ext'] ?? null) === 'agentools.response' && ($priorAttrs['version'] ?? null) === 1) {
                $prior[] = ResponseIdentity::fromArray(Shape::record($priorAttrs['data'] ?? null));
            }
        }

        if (! $previous instanceof MessageSnapshot || count($prior) !== 1 || $previous->channel->value !== $command->channelId()
            || (string) $previous->sender !== (string) $context->actor()
            || $prior[0]->assistant !== $response->assistant || $prior[0]->session !== $response->session
            || $prior[0]->turn !== $response->turn || $prior[0]->version >= $response->version) {
            throw new NodePayloadException('invalid_supersedes');
        }
    }

    /**
     * @param  list<SourceReference>  $references
     * @param  list<array{0: SourceReference, 1: int}>  $pins
     */
    private function assertSourcesAndPins(
        OperationContext $context,
        MessagePipeData $command,
        ResponseIdentity $response,
        array $references,
        array $pins,
    ): void {
        $content = $command->content();
        assert($content instanceof MessageDocument);

        $revisions = [];
        foreach ($pins as [$reference, $revision]) {
            $revisions[$reference->key()] = $revision;
        }

        $direct = [];
        foreach ($references as $reference) {
            if ($reference->owner !== 'chatom' && $this->authority instanceof ReferenceResponseAuthority) {
                if (! $this->authority->permitsReference(
                    $context->space(),
                    ChannelId::from($command->channelId()),
                    $context->actor(),
                    $response,
                    $content,
                    $reference,
                    $revisions[$reference->key()] ?? null,
                )) {
                    throw new NodePayloadException('source_unavailable');
                }
            } else {
                $direct[] = $reference;
            }
        }

        $grants = $this->sources->visible($context->space(), $context->actor(), $direct);
        $external = $this->sources->externalRevisions($context->space(), $context->actor(), $direct);
        foreach ($direct as $reference) {
            if (! ($grants[$reference->key()] ?? false)) {
                throw new NodePayloadException('source_unavailable');
            }
        }

        // A citation pin is an integrity condition, never an alternative source grant.
        $pinnedSnapshots = $this->pinned->loadPinnedSnapshots(
            $context->space(),
            array_map(static fn (array $pin): SourceReference => $pin[0], $pins),
        );

        foreach ($pins as [$reference, $revision]) {
            if ($reference->owner !== 'chatom') {
                if (! $this->authority instanceof ReferenceResponseAuthority && ($external[$reference->key()] ?? null) !== $revision) {
                    throw new NodePayloadException('source_revision_unavailable');
                }

                continue;
            }

            if (! $this->pinned->matchesPinnedChatomMessage($reference, $revision, $pinnedSnapshots)) {
                throw new NodePayloadException('source_revision_unavailable');
            }
        }
    }
}
