<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTopicTagStoreRepository;
use Chatom\Forum\Taxonomy\Internal\Services\ForumTagRuleValidator;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Forum\Topics\Internal\Services\ForumTopicAuthorization;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Opens a forum topic atomically: in ONE transaction it creates a forum_topic
 * channel (title carried on the create — no follow-up update), inserts the
 * chatom_forum_topics sidecar row with a slug uniquely derived from the title,
 * sends the first post THROUGH MessageService::send (so it traverses the send
 * pipeline and writes the Outbox — never a raw Message::create), then stamps
 * forum_topics.first_message_id.
 *
 * The whole sequence is one DB::transaction, so a failure at any step (e.g. the
 * first-post send throwing) rolls the channel and topic back whole — no orphans.
 * The slug unique index is the source of truth: the availability probe is only an
 * optimisation for the common sequential-duplicate case; a rare concurrent race is
 * caught and retried with a freshly derived slug.
 */
final readonly class CreateTopicAction
{
    /**
     * Bound on slug re-derivation when a concurrent create grabs the same slug
     * between our availability probe and our INSERT, so a non-slug unique failure
     * cannot loop forever.
     */
    private const MAX_SLUG_ATTEMPTS = 5;

    public function __construct(
        private Channels $channels,
        private Messages $messages,
        private ActorDirectory $actors,
        private ForumTopicReadRepository $topics,
        private ForumTopicStoreRepository $store,
        private ForumCategoryReadRepository $categories,
        private ForumTagReadRepository $tags,
        private ForumTopicTagStoreRepository $topicTags,
        private ForumTagRuleValidator $ruleValidator,
        private ForumTopicAuthorization $authorization,
        private ForumCompanionContext $context,
    ) {}

    public function execute(CreateTopicCommand $command): ForumTopic
    {
        // Resolve taxonomy and enforce ALL taxonomy rules BEFORE opening the
        // transaction: the placement category (the security boundary), the requested
        // tags, the restricted-tag grant (ManageTags) and the category↔tag-group
        // rules. A taxonomy violation must never create a half-open topic.
        $category = $this->resolveCategory($command->categorySlug);
        $tags = $this->resolveTags($command->tagSlugs);

        $this->guardRestrictedTags($tags);
        $this->ruleValidator->validate(category: $category, appliedTags: $tags);

        $base = $this->slugBase($command->title);
        $attempt = 1;

        while (true) {
            try {
                return $this->open($command, $this->availableSlug($base), $category, $tags);
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent topic claimed this slug between the availability probe
                // and our INSERT. The whole transaction rolled back (no orphan
                // channel/topic) — re-derive against the now-committed competitor and
                // retry, bounded so a non-slug unique violation can't spin forever.
                if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $exception;
                }

                $attempt++;
            }
        }
    }

    /**
     * One atomic attempt: create the channel (title included), insert the sidecar
     * row with $slug and the resolved category, apply the validated tag set, send the
     * first post through the pipeline, stamp the pointer.
     *
     * @param  Collection<int, ForumTag>  $tags
     */
    private function open(CreateTopicCommand $command, string $slug, ?ForumCategory $category, Collection $tags): ForumTopic
    {
        return app(SpaceTransactions::class)->run(SpaceId::from(($this->context->space())->getId()), function () use ($command, $slug, $category, $tags): ForumTopic {
            $space = SpaceId::from($command->space ?? $this->context->space()->getId());
            $author = $this->actors->refOf($command->author);
            $channel = $this->channels->create(new CreateChannel(
                type: 'forum_topic',
                createdBy: $author,
                space: $space,
                name: $command->title,
                title: $command->title,
            ));

            $topic = $this->store->create([
                'channel_id' => $channel->id->value,
                'slug' => $slug,
                'forum_mode' => $command->forumMode,
                'category_id' => $category !== null ? (string) $category->id : null,
            ]);

            $this->topicTags->sync(
                channelId: $channel->id->value,
                tagIds: $tags->map(static fn (ForumTag $tag): string => (string) $tag->id)->all(),
            );

            $message = $this->messages->send(new SendMessage(
                channel: $channel->id,
                sender: $author,
                content: $command->content ?? MessageDocument::fromPlainText($command->body),
                space: $space,
            ));

            return $this->store->update(
                topic: $topic,
                attributes: ['first_message_id' => $message->message->id->value],
            );
        });
    }

    /**
     * Resolve the placement category by slug, or null when the topic is opened at the
     * root. An unknown slug is a 422 — the client referenced a category that does not
     * exist.
     *
     * @throws ValidationException
     */
    private function resolveCategory(?string $slug): ?ForumCategory
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        $category = $this->categories->findBySlug($slug);

        if ($category === null) {
            throw ValidationException::withMessages(['category' => "Unknown forum category [{$slug}]."]);
        }

        return $category;
    }

    /**
     * Resolve the requested tags by slug in one query. An unknown slug is a 422 —
     * every requested tag must resolve to a real tag before it can be applied or
     * rule-checked.
     *
     * @param  array<int, string>  $slugs
     * @return Collection<int, ForumTag>
     *
     * @throws ValidationException
     */
    private function resolveTags(array $slugs): Collection
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));

        if ($slugs === []) {
            return new Collection;
        }

        $tags = $this->tags->findBySlugs($slugs);

        if ($tags->count() !== count($slugs)) {
            throw ValidationException::withMessages(['tags' => 'One or more requested tags do not exist.']);
        }

        return $tags;
    }

    /**
     * Enforce the restricted-tag gate: applying ANY is_restricted tag requires the
     * forum_topic ManageTags grant for the author's seat role. Lacking it is a 403
     * (HttpException 403), not a 422 — it is an authorization failure, not a bad
     * payload. Unrestricted tags never consult the grant. Restricted tags NEVER
     * change visibility; this gates only who may APPLY them.
     *
     * @param  Collection<int, ForumTag>  $tags
     */
    private function guardRestrictedTags(Collection $tags): void
    {
        $hasRestricted = $tags->contains(static fn (ForumTag $tag): bool => $tag->is_restricted);

        if (! $hasRestricted) {
            return;
        }

        if (! $this->authorization->canManageTagsAsCreator()) {
            throw new HttpException(
                statusCode: HttpResponse::HTTP_FORBIDDEN,
                message: 'Applying a restricted tag requires the manage-tags grant.',
            );
        }
    }

    private function slugBase(string $title): string
    {
        $base = Str::slug($title);

        return $base === '' ? 'topic' : $base;
    }

    /**
     * The first free slug for $base by optimistic probe: base, base-2, base-3, …
     * Handles the common sequential-duplicate case without a failed INSERT; the rare
     * concurrent race is caught and retried in execute().
     */
    private function availableSlug(string $base): string
    {
        $slug = $base;
        $suffix = 2;

        while ($this->topics->slugExists($slug)) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
