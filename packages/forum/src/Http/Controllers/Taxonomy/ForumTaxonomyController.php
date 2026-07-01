<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Controllers\Taxonomy;

use Chatom\Forum\Http\Resources\Taxonomy\ForumCategoryResource;
use Chatom\Forum\Http\Resources\Taxonomy\ForumTagResource;
use Chatom\Forum\Repositories\Taxonomy\ForumCategoryReadRepository;
use Chatom\Forum\Repositories\Taxonomy\ForumTagReadRepository;
use Chatom\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Thin HTTP entry for the forum taxonomy reads: the category tree and the tag list.
 * Both are small, public-to-members, read-mostly lists returned as simple ordered
 * collections (no cursor, per the existing convention for small taxonomies). Reads
 * flow through the read repositories; no Eloquent calls live here.
 *
 * The taxonomy itself carries no visibility decision — category-first security gates
 * topic visibility on the category ACL when a topic is viewed, not on listing the
 * taxonomy.
 */
final class ForumTaxonomyController extends Controller
{
    public function __construct(
        private readonly ForumCategoryReadRepository $categories,
        private readonly ForumTagReadRepository $tags,
    ) {}

    /**
     * The category tree (ordered for navigation) behind GET /forum/categories.
     */
    public function categories(): JsonResponse
    {
        return ForumCategoryResource::collection($this->categories->all())->response();
    }

    /**
     * The tag list behind GET /forum/tags.
     */
    public function tags(): JsonResponse
    {
        return ForumTagResource::collection($this->tags->all())->response();
    }
}
