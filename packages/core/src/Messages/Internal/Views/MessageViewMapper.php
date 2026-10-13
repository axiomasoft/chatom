<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Views;

use ArrayObject;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Reactions\Internal\Views\ReactionViewMapper;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Data\FileReference;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;

final readonly class MessageViewMapper
{
    /** Set on a message whose content a replay frame withheld: its files are not read back either. */
    public const string WITHHELD_RELATION = 'chatom_withheld';

    public function __construct(
        private ReactionViewMapper $reactions,
        private MessageExtensionResolver $nodes,
        private ActorDirectory $actors,
        private Capabilities $capabilities,
        private FilelessMessages $fileless,
    ) {}

    /** A message this run created without files in its command has none, so reading it back asks no provider. */
    public function markFileless(Message $message): void
    {
        $this->fileless->mark($message);
    }

    /** @param list<ResolvedExtension>|null $resolvedNodes */
    public function map(Message $message, Space $space, ?array $resolvedNodes = null, bool $loadContributions = true): MessageView
    {
        $plugins = resolve(PluginContributions::class);

        if ($loadContributions) {
            $message->loadMissing($plugins->messageEagerLoads($space));
        }

        return $this->view(
            message: $message,
            nodes: $resolvedNodes ?? $this->nodes->resolve(message: $message, space: $space->getId()),
            contributors: $plugins->messageContributors(),
            files: $loadContributions ? $this->files($space, [$message]) : null,
        );
    }

    /**
     * @param  list<ResolvedExtension>  $nodes
     * @param  list<MessageContributor>  $contributors
     * @param  array<string, list<FileReference>>|null  $files  null = no files capability or provider for the space
     */
    private function view(Message $message, array $nodes, array $contributors, ?array $files): MessageView
    {
        $content = $message->content;
        $summary = $this->reactionSummary($message->reaction_summary);
        $sender = ActorRef::of($message->sender_type, $message->sender_id);

        return new MessageView(
            id: MessageId::from(Values::string($message->getKey())),
            channel: ChannelId::from($message->channel_id),
            sender: $sender,
            type: $message->type,
            status: $message->status,
            content: MessageDocument::fromArray(is_array($content) ? $content : ['type' => 'doc', 'content' => []]),
            body: Values::string($message->body),
            silent: (bool) $message->getAttribute('silent'),
            replyTo: $this->id($message->reply_to_id),
            parent: $this->id($message->parent_id),
            reactions: $this->reactions->summary(is_array($summary) ? $summary : []),
            clientMessageId: $this->nullableString($message->getAttribute('client_message_id')),
            position: Values::integer($message->position),
            revision: Values::integer($message->revision),
            extraData: $this->array($message->getAttribute('extra_data')),
            nodes: $nodes,
            contributions: $this->contributions(message: $message, contributors: $contributors),
            extra: [],
            editedAt: $this->date($message->getAttribute('edited_at')),
            createdAt: $this->date($message->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
            updatedAt: $this->date($message->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
            reactionSummary: is_array($summary) ? $summary : null,
            senderKind: $this->senderKind($sender),
            attachments: $files === null ? null : ($files[Values::string($message->getKey())] ?? []),
        );
    }

    private function senderKind(ActorRef $sender): ?ActorKind
    {
        try {
            return $this->actors->kindOf($sender);
        } catch (UnknownActorTypeException) {
            // A retired provider must not make existing history unreadable.
            return null;
        }
    }

    /**
     * @param  array<int, Message>  $messages
     * @return array<string, MessageView>
     */
    public function mapMany(array $messages, Space $space, bool $loadContributions = true): array
    {
        // Contributors and relations are resolved once for the batch, not once per message.
        $plugins = resolve(PluginContributions::class);
        $relations = $plugins->messageEagerLoads($space);

        if ($loadContributions && $relations !== [] && $messages !== []) {
            new Collection($messages)->loadMissing($relations);
        }
        $nodes = $this->nodes->resolveMany(messages: $messages, space: $space->getId());
        $contributors = $plugins->messageContributors();
        // One provider call per space and page, never one per message.
        $files = $loadContributions ? $this->files($space, array_values($messages)) : null;
        $views = [];
        foreach ($messages as $message) {
            $id = Values::string($message->getKey());
            $views[$id] = $this->view(message: $message, nodes: $nodes[$id] ?? [], contributors: $contributors, files: $files);
        }

        return $views;
    }

    /**
     * The files of the messages from the registered provider, or null when the space has no files capability or no
     * plugin provides files. A withheld message and one created without files are not asked.
     *
     * @param  list<Message>  $messages
     * @return array<string, list<FileReference>>|null
     */
    private function files(Space $space, array $messages): ?array
    {
        $source = resolve(PluginContributions::class)->messageFileSource();

        if ($source === null || ! $this->capabilities->enabled(SpaceId::from($space->getId()), Capability::Attachments)) {
            return null;
        }
        $ids = [];

        foreach ($messages as $message) {
            if (! $this->withheld($message) && ! $this->fileless->has($message)) {
                $ids[] = Values::string($message->getKey());
            }
        }

        return $ids === [] ? [] : $source->files($space, $ids);
    }

    private function withheld(Message $message): bool
    {
        return $message->relationLoaded(self::WITHHELD_RELATION);
    }

    private function id(mixed $value): ?MessageId
    {
        return is_string($value) || is_int($value) ? MessageId::from($value) : null;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }

    /** @return array<string, int|array{count?: int, me?: bool}>|null */
    private function reactionSummary(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $summary = [];
        foreach ($value as $key => $entry) {
            if (! is_array($entry)) {
                $summary[(string) $key] = Values::integer($entry);

                continue;
            }
            $count = [];

            if (array_key_exists('count', $entry)) {
                $count['count'] = Values::integer($entry['count']);
            }

            if (array_key_exists('me', $entry)) {
                $count['me'] = (bool) $entry['me'];
            }
            $summary[(string) $key] = $count;
        }

        return $summary;
    }

    /** @return array<string, mixed>|null */
    private function array(mixed $value): ?array
    {
        return $value instanceof ArrayObject ? Values::record($value->getArrayCopy()) : (is_array($value) ? Values::record($value) : null);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @param  list<MessageContributor>  $contributors
     * @return array<string, mixed>
     */
    private function contributions(Message $message, array $contributors): array
    {
        $fields = [];

        foreach ($contributors as $contribution) {
            $fields = array_merge($fields, $contribution->viewFields($message));
        }

        return $fields;
    }
}
