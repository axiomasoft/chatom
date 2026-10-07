<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Forum\Internal\Pipeline\Facts\ResolvedTaxonomy;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Services\ForumTopicAuthorization;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * forum.create-topic / Authorize: the CreateTopic grant of the configured creator role, then the placement category
 * and the requested tags. The restricted-tag grant (ManageTags) needs the tags resolved, so resolution lives here:
 * an unknown category or tag is a 422, applying a restricted tag without ManageTags a 403 — both before a single
 * row is written. The resolved taxonomy is handed to the next stages as a fact.
 */
final readonly class AuthorizeCreateTopic implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumTopicAuthorization $authorization,
        private ForumCategoryReadRepository $categories,
        private ForumTagReadRepository $tags,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CreateTopicCommand);

        $this->guard->assertActsAs($context, $command->author);
        $this->guard->assertAllowed($this->authorization->canCreateTopic());

        $category = $this->resolveCategory($command->categorySlug);
        $tags = $this->resolveTags($command->tagSlugs);

        $this->guardRestrictedTags($tags);
        $context->put(new ResolvedTaxonomy($category, $tags));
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

        if (! $category instanceof ForumCategory) {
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
        if ($tags->doesntContain(static fn (ForumTag $tag): bool => $tag->is_restricted)) {
            return;
        }

        if (! $this->authorization->canManageTagsAsCreator()) {
            throw new HttpException(
                statusCode: HttpResponse::HTTP_FORBIDDEN,
                message: 'Applying a restricted tag requires the manage-tags grant.',
            );
        }
    }
}
