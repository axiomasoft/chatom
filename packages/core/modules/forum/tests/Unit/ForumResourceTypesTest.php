<?php

declare(strict_types=1);

use Chatom\Forum\Taxonomy\Internal\Http\Resources\ForumCategoryResource;
use Chatom\Forum\Taxonomy\Internal\Http\Resources\ForumTagResource;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Http\Resources\ForumTopicResource;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Http\Request;

it('serializes bigint taxonomy identities as strings and preserves null parents', function (): void {
    $category = new ForumCategory;
    $category->setRawAttributes(['id' => 42, 'parent_id' => 0, 'position' => 0]);
    $tag = new ForumTag;
    $tag->setRawAttributes(['id' => 43, 'parent_id' => null, 'type' => 'facet', 'is_restricted' => 0]);

    $categoryData = ForumCategoryResource::make($category)->resolve(new Request);
    $tagData = ForumTagResource::make($tag)->resolve(new Request);
    expect($categoryData['id'])->toBe('42')
        ->and($categoryData['parent_id'])->toBe('0')
        ->and($categoryData['position'])->toBe(0)
        ->and($tagData['id'])->toBe('43')
        ->and($tagData['parent_id'])->toBeNull()
        ->and($tagData['is_restricted'])->toBeFalse();
});

it('preserves bigint topic pointers and sparse viewer state', function (): void {
    $topic = new ForumTopic;
    $topic->setRawAttributes([
        'channel_id' => 42, 'first_message_id' => 43, 'accepted_message_id' => null,
        'accepted_by_member_id' => null, 'view_count' => 0, 'needs_rerank' => 0,
        'hot_score' => 0, 'top_score' => 0, 'hot_rank_key' => '0', 'top_rank_key' => '0',
    ]);
    $data = ForumTopicResource::make($topic)->resolve(new Request);
    expect($data['channel_id'])->toBe('42')
        ->and($data['first_message_id'])->toBe('43')
        ->and($data['accepted_message_id'])->toBeNull()
        ->and($data['accepted_by'])->toBeNull()
        ->and($data['view_count'])->toBe(0)
        ->and($data['needs_rerank'])->toBeFalse()
        ->and($data['viewer_state'])->toBeNull();
});
