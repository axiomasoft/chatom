<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroup;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroupMember;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-2 (taxonomy) end-to-end against the real registered forum routes
 * (chatom.forum.topics.store/index, categories.index, tags.index) on SQLite + Null
 * drivers. Proves every acceptance criterion of the category/tag/tag-group taxonomy:
 *
 *  - the six taxonomy tables apply on SQLite;
 *  - a topic is created in a category with tags[], validated against the
 *    category_tag_rules (required/min/max/exclusive) — 422 on violation;
 *  - applying a restricted tag is gated by the forum_topic ManageTags grant (403
 *    without it, success with it);
 *  - CATEGORY-FIRST: tags NEVER change visibility — a viewer who can see a topic
 *    still sees it regardless of its tags; the category ACL (not tags) is the
 *    visibility boundary;
 *  - GET /forum/topics?category=&tag= filters correctly (latest order); GET
 *    /forum/categories and /forum/tags return the taxonomy.
 *
 * Actor wiring mirrors ForumTopicCrudTest: a header-driven ActorProvider bound via
 * config('chatom.user.resolver') resolves the acting Actor from X-Chatom-Actor.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function taxoActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : taxoActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return taxoActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function taxoHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function taxoUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP with an optional category + tags[] payload.
 */
function openTaxonomyTopic(string|int $actorId, array $payload): TestResponse
{
    return test()->postJson(taxoUrl('topics.store'), $payload, taxoHeaders($actorId));
}

function makeCategory(string $slug, ?string $title = null, int $position = 0): ForumCategory
{
    return ForumCategory::query()->create([
        'slug' => $slug,
        'title' => $title ?? ucfirst($slug),
        'position' => $position,
    ]);
}

function makeTag(string $slug, array $attributes = []): ForumTag
{
    return ForumTag::query()->create(array_merge([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'type' => 'facet',
        'is_restricted' => false,
    ], $attributes));
}

/**
 * Build a tag-group holding the given tags and place a rule on the category.
 *
 * @param  array<int, ForumTag>  $tags
 * @param  array<string, mixed>  $rule
 */
function makeGroupRule(ForumCategory $category, string $name, array $tags, array $rule): ForumTagGroup
{
    $group = ForumTagGroup::query()->create(['name' => $name]);

    foreach ($tags as $tag) {
        ForumTagGroupMember::query()->create([
            'tag_group_id' => (string) $group->id,
            'tag_id' => (string) $tag->id,
        ]);
    }

    ForumCategoryTagRule::query()->create(array_merge([
        'category_id' => (string) $category->id,
        'tag_group_id' => (string) $group->id,
    ], $rule));

    return $group;
}

// ===========================================================================
// AC1 — migrations apply on SQLite
// ===========================================================================

it('applies all six taxonomy tables on SQLite', function (): void {
    expect(Schema::hasTable((new ForumCategory)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumCategory)->getTable(), [
            'id', 'parent_id', 'slug', 'title', 'position', 'config', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasTable((new ForumTag)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumTag)->getTable(), [
            'id', 'parent_id', 'slug', 'title', 'type', 'is_restricted',
        ]))->toBeTrue()
        ->and(Schema::hasTable((new ForumTagGroup)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumTagGroup)->getTable(), ['id', 'name', 'parent_tag_id']))->toBeTrue()
        ->and(Schema::hasTable((new ForumTagGroupMember)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumTagGroupMember)->getTable(), ['tag_group_id', 'tag_id']))->toBeTrue()
        ->and(Schema::hasTable((new ForumTopicTag)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumTopicTag)->getTable(), ['channel_id', 'tag_id']))->toBeTrue()
        ->and(Schema::hasTable((new ForumCategoryTagRule)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new ForumCategoryTagRule)->getTable(), [
            'id', 'category_id', 'tag_group_id', 'required', 'min_count', 'max_count', 'exclusive', 'display_order',
        ]))->toBeTrue();
});

// ===========================================================================
// AC5 — taxonomy read endpoints
// ===========================================================================

it('returns the category tree from GET /forum/categories in position order', function (): void {
    makeCategory('announce', 'Announcements', position: 2);
    makeCategory('general', 'General', position: 1);

    $response = $this->getJson(taxoUrl('categories.index'), taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['general', 'announce'])
        ->and($response->json('data.0'))->toHaveKeys(['id', 'slug', 'title', 'position']);
});

it('returns the tag list from GET /forum/tags', function (): void {
    makeTag('bug', ['title' => 'Bug', 'type' => 'workflow']);
    makeTag('feature', ['title' => 'Feature', 'is_restricted' => true]);

    $response = $this->getJson(taxoUrl('tags.index'), taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    $byslug = collect($response->json('data'))->keyBy('slug');

    expect($byslug)->toHaveKeys(['bug', 'feature'])
        ->and($byslug['bug']['type'])->toBe('workflow')
        ->and($byslug['feature']['is_restricted'])->toBeTrue()
        ->and($byslug['bug']['is_restricted'])->toBeFalse();
});

// ===========================================================================
// AC2 — topic created in a category with tags[]; rules validated
// ===========================================================================

it('creates a topic in a category carrying unrestricted tags', function (): void {
    $category = makeCategory('general');
    $bug = makeTag('bug');
    $help = makeTag('help');

    $response = openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Tagged Topic',
        'body' => 'first post',
        'category' => 'general',
        'tags' => ['bug', 'help'],
    ])->assertCreated();

    $channelId = $response->json('data.channel_id');

    $topic = ForumTopic::query()->findOrFail($channelId);
    expect((string) $topic->category_id)->toBe((string) $category->id);

    // The two tags are applied via the topic-tags pivot.
    $applied = ForumTopicTag::query()->where('channel_id', $channelId)->pluck('tag_id')->all();
    expect(collect($applied)->map(fn ($id) => (string) $id)->sort()->values()->all())
        ->toBe(collect([(string) $bug->id, (string) $help->id])->sort()->values()->all());
});

it('422s an unknown category slug on create (no topic created)', function (): void {
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Ghost Category',
        'body' => 'post',
        'category' => '4a465d3b-2aad-f57d-5d0e-07e5f5be873b',
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/category']);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(Channel::query()->count())->toBe(0);
});

it('422s an unknown tag slug on create', function (): void {
    makeCategory('general');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Ghost Tag',
        'body' => 'post',
        'category' => 'general',
        'tags' => ['ed62cb50-9839-9a86-d8cf-470ba458930b'],
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/tags']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('422s when a REQUIRED tag-group has no applied tag', function (): void {
    $category = makeCategory('qa');
    $question = makeTag('question', ['type' => 'topic_type']);
    $announce = makeTag('announce-type', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$question, $announce], ['required' => true]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Missing Required',
        'body' => 'post',
        'category' => 'qa',
        'tags' => [],
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/tags']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('creates the topic when the REQUIRED tag-group is satisfied', function (): void {
    $category = makeCategory('qa');
    $question = makeTag('question', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$question], ['required' => true]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Required Satisfied',
        'body' => 'post',
        'category' => 'qa',
        'tags' => ['question'],
    ])->assertCreated();

    expect(ForumTopic::query()->count())->toBe(1);
});

it('422s when MORE than max_count tags from a group are applied', function (): void {
    $category = makeCategory('qa');
    $a = makeTag('topic-a', ['type' => 'topic_type']);
    $b = makeTag('topic-b', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$a, $b], ['max_count' => 1]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Too Many',
        'body' => 'post',
        'category' => 'qa',
        'tags' => ['topic-a', 'topic-b'],
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/tags']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('422s when FEWER than min_count tags from a group are applied', function (): void {
    $category = makeCategory('qa');
    $a = makeTag('topic-a', ['type' => 'topic_type']);
    $b = makeTag('topic-b', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$a, $b], ['min_count' => 2]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Too Few',
        'body' => 'post',
        'category' => 'qa',
        'tags' => ['topic-a'],
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/tags']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('422s when an EXCLUSIVE group gets more than one tag', function (): void {
    $category = makeCategory('qa');
    $a = makeTag('topic-a', ['type' => 'topic_type']);
    $b = makeTag('topic-b', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$a, $b], ['exclusive' => true]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Not Exclusive',
        'body' => 'post',
        'category' => 'qa',
        'tags' => ['topic-a', 'topic-b'],
    ])->assertStatus(422)->assertJsonFragment(['pointer' => '#/tags']);

    expect(ForumTopic::query()->count())->toBe(0);
});

it('creates the topic when an EXCLUSIVE group gets exactly one tag', function (): void {
    $category = makeCategory('qa');
    $a = makeTag('topic-a', ['type' => 'topic_type']);
    $b = makeTag('topic-b', ['type' => 'topic_type']);
    makeGroupRule($category, 'Topic Type', [$a, $b], ['exclusive' => true]);

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Exclusive Ok',
        'body' => 'post',
        'category' => 'qa',
        'tags' => ['topic-a'],
    ])->assertCreated();

    expect(ForumTopic::query()->count())->toBe(1);
});

it('allows any tag set in a category with no rules', function (): void {
    makeCategory('free');
    makeTag('one');
    makeTag('two');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'title' => 'Unconstrained',
        'body' => 'post',
        'category' => 'free',
        'tags' => ['one', 'two'],
    ])->assertCreated();

    expect(ForumTopic::query()->count())->toBe(1);
});

// ===========================================================================
// AC3 — restricted tag gated by the forum_topic ManageTags grant
// ===========================================================================

it('403s applying a restricted tag without the ManageTags grant (no topic created)', function (): void {
    // Default creator role is Member: it carries CreateTopic but NOT ManageTags, so
    // applying an is_restricted tag is forbidden — a 403, not a silent drop.
    makeCategory('general');
    makeTag('internal', ['is_restricted' => true]);

    openTaxonomyTopic('would-be-author', [
        'title' => 'Restricted Attempt',
        'body' => 'post',
        'category' => 'general',
        'tags' => ['internal'],
    ])->assertStatus(403);

    expect(ForumTopic::query()->count())->toBe(0)
        ->and(Channel::query()->count())->toBe(0)
        ->and(ForumTopicTag::query()->count())->toBe(0);
});

it('succeeds applying a restricted tag WITH the ManageTags grant', function (): void {
    // Seat authors as Moderator — the forum_topic grant matrix grants Moderator
    // both CreateTopic and ManageTags, so the restricted tag may be applied.
    ChatomConfig::set('chatom-forum.creator_role', MemberRole::Moderator->value);

    makeCategory('general');
    $internal = makeTag('internal', ['is_restricted' => true]);

    $response = openTaxonomyTopic('d9f32dfe-9070-19c5-878e-32ec0319f32c', [
        'title' => 'Restricted Allowed',
        'body' => 'post',
        'category' => 'general',
        'tags' => ['internal'],
    ])->assertCreated();

    $channelId = $response->json('data.channel_id');

    expect(
        ForumTopicTag::query()->where('channel_id', $channelId)->where('tag_id', (string) $internal->id)->exists(),
    )->toBeTrue();
});

it('does NOT consult the ManageTags grant for unrestricted tags', function (): void {
    // Default Member role lacks ManageTags, yet an unrestricted tag applies fine.
    makeCategory('general');
    makeTag('public-tag', ['is_restricted' => false]);

    openTaxonomyTopic('717982dd-6ff5-72fd-8e4c-2d9ceb205148', [
        'title' => 'Public Tag',
        'body' => 'post',
        'category' => 'general',
        'tags' => ['public-tag'],
    ])->assertCreated();

    expect(ForumTopic::query()->count())->toBe(1);
});

// ===========================================================================
// AC4 — CATEGORY-FIRST: tags NEVER change visibility
// ===========================================================================

it('lets the author see their own tagged topic regardless of tags', function (): void {
    ChatomConfig::set('chatom-forum.creator_role', MemberRole::Moderator->value);

    makeCategory('general');
    makeTag('internal', ['is_restricted' => true]);
    makeTag('public-tag');

    $created = openTaxonomyTopic('d9f32dfe-9070-19c5-878e-32ec0319f32c', [
        'title' => 'Visible Tagged',
        'body' => 'first post',
        'category' => 'general',
        'tags' => ['internal', 'public-tag'],
    ])->assertCreated();

    $slug = $created->json('data.slug');

    // The same author (channel member) sees the topic; the restricted tag does not
    // hide it — visibility is the channel/category boundary, never the tags.
    $this->getJson(taxoUrl('topics.show', ['slug' => $slug]), taxoHeaders('d9f32dfe-9070-19c5-878e-32ec0319f32c'))
        ->assertOk()
        ->assertJsonPath('data.slug', $slug);
});

it('still 404s a NON-member regardless of the topic tags (category ACL, not tags)', function (): void {
    ChatomConfig::set('chatom-forum.creator_role', MemberRole::Moderator->value);

    makeCategory('general');
    makeTag('public-tag');

    $created = openTaxonomyTopic('d9f32dfe-9070-19c5-878e-32ec0319f32c', [
        'title' => 'Member Boundary',
        'body' => 'post',
        'category' => 'general',
        'tags' => ['public-tag'],
    ])->assertCreated();

    $slug = $created->json('data.slug');

    // An outsider (not seated on the channel) is rejected by the channel/category
    // visibility boundary — the presence of a public tag does NOT grant access, and
    // (mirroring the inverse) a restricted tag would not have hidden it from a member.
    $this->getJson(taxoUrl('topics.show', ['slug' => $slug]), taxoHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'))
        ->assertStatus(404)->assertJsonPath('code', 'channel_not_found');
});

// ===========================================================================
// AC5 — GET /forum/topics?category=&tag= filters (latest order)
// ===========================================================================

it('filters the topic list by ?category= slug', function (): void {
    makeCategory('alpha');
    makeCategory('beta');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'In Alpha', 'body' => 'p', 'category' => 'alpha'])->assertCreated();
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'In Beta', 'body' => 'p', 'category' => 'beta'])->assertCreated();

    $response = $this->getJson(taxoUrl('topics.index').'?category=alpha', taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['in-alpha']);
});

it('filters the topic list by ?tag= slug', function (): void {
    makeCategory('general');
    makeTag('hot');
    makeTag('cold');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Hot Topic', 'body' => 'p', 'category' => 'general', 'tags' => ['hot']])->assertCreated();
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Cold Topic', 'body' => 'p', 'category' => 'general', 'tags' => ['cold']])->assertCreated();

    $response = $this->getJson(taxoUrl('topics.index').'?tag=hot', taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['hot-topic']);
});

it('combines ?category= and ?tag= filters', function (): void {
    makeCategory('alpha');
    makeCategory('beta');
    makeTag('hot');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Alpha Hot', 'body' => 'p', 'category' => 'alpha', 'tags' => ['hot']])->assertCreated();
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Beta Hot', 'body' => 'p', 'category' => 'beta', 'tags' => ['hot']])->assertCreated();
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Alpha Plain', 'body' => 'p', 'category' => 'alpha'])->assertCreated();

    $response = $this->getJson(taxoUrl('topics.index').'?category=alpha&tag=hot', taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['alpha-hot']);
});

it('returns an empty page (not a 404) for an unknown filter slug', function (): void {
    makeCategory('general');
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Present', 'body' => 'p', 'category' => 'general'])->assertCreated();

    $this->getJson(taxoUrl('topics.index').'?category=nope', taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->getJson(taxoUrl('topics.index').'?tag=nope', taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('lists topics in latest order (newest first) with the applied tags embedded', function (): void {
    makeCategory('general');
    makeTag('first-tag');

    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Older', 'body' => 'p', 'category' => 'general', 'tags' => ['first-tag']])->assertCreated();
    // Distinct created_at so the newest-first order is deterministic.
    Carbon::setTestNow(now()->addMinutes(5));
    openTaxonomyTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', ['title' => 'Newer', 'body' => 'p', 'category' => 'general'])->assertCreated();
    Carbon::setTestNow();

    $response = $this->getJson(taxoUrl('topics.index'), taxoHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    $slugs = collect($response->json('data'))->pluck('slug')->all();
    expect($slugs)->toBe(['newer', 'older']);

    // The tags relation is embedded for the tagged topic (facets, not visibility).
    $olderRow = collect($response->json('data'))->firstWhere('slug', 'older');
    expect(collect($olderRow['tags'])->pluck('slug')->all())->toBe(['first-tag']);
});
