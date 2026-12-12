<?php

declare(strict_types=1);

use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroup;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('rejects a self-parent and a taxonomy cycle', function (): void {
    $root = ForumCategory::query()->create([
        'slug' => 'root',
        'title' => 'Root',
    ]);

    $child = ForumCategory::query()->create([
        'slug' => 'child',
        'title' => 'Child',
        'parent_id' => $root->id,
    ]);

    expect(fn () => $root->update(['parent_id' => $root->id]))
        ->toThrow(ValidationException::class);

    expect(fn () => $root->update(['parent_id' => $child->id]))
        ->toThrow(ValidationException::class);
});

it('rejects a tag-rule bound that is negative or inverted', function (): void {
    $category = ForumCategory::query()->create(['slug' => 'rules', 'title' => 'Rules']);
    $group = ForumTagGroup::query()->create(['name' => 'Kind']);

    expect(fn () => ForumCategoryTagRule::query()->create([
        'category_id' => $category->id,
        'tag_group_id' => $group->id,
        'min_count' => 3,
        'max_count' => 1,
    ]))->toThrow(ValidationException::class);
});

it('rejects a tag parent cycle', function (): void {
    $parent = ForumTag::query()->create([
        'slug' => 'parent',
        'title' => 'Parent',
        'type' => 'facet',
    ]);
    $child = ForumTag::query()->create([
        'slug' => 'child',
        'title' => 'Child',
        'type' => 'facet',
        'parent_id' => $parent->id,
    ]);

    expect(fn () => $parent->update(['parent_id' => $child->id]))
        ->toThrow(ValidationException::class);
});

it('fails closed when two dedicated spaces claim the forum topic table on one connection', function (): void {
    $forum = (new Space)->id('forum')->tables([
        'channels' => 'forum_channels',
        'members' => 'forum_members',
        'messages' => 'forum_messages',
    ]);
    $other = (new Space)->id('board')->tables([
        'channels' => 'board_channels',
        'members' => 'board_members',
        'messages' => 'board_messages',
        'topics' => 'chatom_forum_topics',
    ]);

    $forum = materializeSpaceFixture($forum);
    $other = materializeSpaceFixture($other);
    expect(fn () => (new ForumCompanionContext)->assertSingleContext([$forum, $other], 'forum'))
        ->toThrow(ForumSpaceMisconfiguredException::class);
});

it('allows the same companion table name on a distinct connection', function (): void {
    $forum = (new Space)->id('forum')->connection('sqlite')->tables([
        'channels' => 'forum_channels',
    ]);
    $other = (new Space)->id('board')->connection('mysql')->tables([
        'topics' => 'chatom_forum_topics',
    ]);

    (new ForumCompanionContext)->assertSingleContext([$forum, $other], 'forum');

    expect(true)->toBeTrue();
});

it('keeps the rank key identical to the formatted score', function (): void {
    expect(ForumRankKey::fromFloat(30.25))->toBe('100000000030.25000000')
        ->and(ForumRankKey::fromFloat(-0.25))->toBe('099999999999.75000000')
        ->and(ForumRankKey::zero())->toBe('100000000000.00000000');
});

it('keeps the decimal point in rank cursor keys under a decimal comma locale', function (): void {
    $previous = setlocale(LC_NUMERIC, '0');
    try {
        if (setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'de_DE.UTF-8', 'ru_RU.UTF-8', 'en_DK.UTF-8') === false
            || localeconv()['decimal_point'] !== ',') {
            $this->markTestSkipped('A locale with a decimal comma is required.');
        }

        expect(ForumRankKey::fromFloat(30.25))->toBe('100000000030.25000000')
            ->and(ForumRankKey::zero())->toBe('100000000000.00000000');
    } finally {
        if ($previous !== false) {
            setlocale(LC_NUMERIC, $previous);
        }
    }
});
